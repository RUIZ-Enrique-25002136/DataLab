<?php

declare(strict_types=1);

use App\Core\View;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class ViewTest extends TestCase
{
    private string $viewsDir;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->viewsDir = dirname(__DIR__, 2) . '/src/views';
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testRenderWrapsViewInsideLayoutWithDefault200Status(): void
    {
        $view = new View($this->viewsDir, [
            'user'        => null,
            'currentPath' => '/',
        ]);

        $response = $view->render('home', [
            'title'       => 'Accueil',
            'description' => 'Description de test',
        ]);

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('<title>Accueil - Datalab</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="Description de test">', $html);
        $this->assertStringNotContainsString('noindex', $html);
        $this->assertStringContainsString('<h1>Bienvenue</h1>', $html);
    }

    public function testRenderSupportsCustomHttpStatusAndNoindexFlag(): void
    {
        $view = new View($this->viewsDir, ['user' => null, 'currentPath' => '/absent']);

        $response = $view->render('404', [
            'title'   => 'Page introuvable',
            'path'    => '/absent',
            'noindex' => true,
        ], 404);

        $html = $response->getContent();
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        $this->assertStringContainsString('404 - Page non trouvée', $html);
    }

    public function testPerRenderDataOverridesSharedVariables(): void
    {
        $view = new View($this->viewsDir, [
            'user'        => null,
            'currentPath' => '/',
        ]);

        $response = $view->render('home', [
            'title'       => 'Override',
            'user'        => ['id' => 7, 'email' => 'override@example.com'],
            'currentPath' => '/account',
        ]);

        $html = $response->getContent();
        $this->assertStringContainsString('override@example.com', $html);
        $this->assertStringContainsString('href="/account" class="nav-item active"', $html);
    }

    public function testLayoutRendersGuestVsAuthenticatedNavigation(): void
    {
        $guestView = new View($this->viewsDir, ['user' => null, 'currentPath' => '/login']);
        $guestHtml = $guestView->render('404', ['title' => 'Guest', 'path' => '/x'])->getContent();

        $this->assertStringContainsString('href="/login" class="nav-item active"', $guestHtml);
        $this->assertStringContainsString('href="/register"', $guestHtml);
        $this->assertStringNotContainsString('href="/logout"', $guestHtml);
        $this->assertStringNotContainsString('href="/members"', $guestHtml);
        $this->assertStringNotContainsString('href="/account"', $guestHtml);

        $authView = new View($this->viewsDir, [
            'user'        => ['id' => 1, 'email' => 'member@example.com'],
            'currentPath' => '/members',
        ]);
        $authHtml = $authView->render('404', ['title' => 'Auth', 'path' => '/x'])->getContent();

        $this->assertStringContainsString('<span class="user-badge">member@example.com</span>', $authHtml);
        $this->assertStringContainsString('href="/members" class="nav-item active"', $authHtml);
        $this->assertStringContainsString('href="/account"', $authHtml);
        $this->assertStringContainsString('href="/logout"', $authHtml);
        $this->assertStringNotContainsString('href="/login"', $authHtml);
        $this->assertStringNotContainsString('href="/register"', $authHtml);
    }

    public function testLayoutEscapesTitleDescriptionAndUserEmail(): void
    {
        $view = new View($this->viewsDir, [
            'user'        => ['id' => 1, 'email' => '"><script>alert(1)</script>@test.fr'],
            'currentPath' => '/',
        ]);

        $html = $view->render('home', [
            'title'       => '<script>t</script>',
            'description' => '" onmouseover="alert(2)',
        ])->getContent();

        $this->assertStringNotContainsString('<script>t</script>', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('" onmouseover="alert(2)', $html);
        $this->assertStringContainsString('&lt;script&gt;t&lt;/script&gt;', $html);
        $this->assertStringContainsString('&quot; onmouseover=&quot;alert(2)', $html);
    }

    public function testPassingContentKeyInDataCurrentlyShadowsRenderedView(): void
    {
        // Documente le comportement actuel de View::render() ($donnees + ['content' => $content])
        $view = new View($this->viewsDir, ['user' => null, 'currentPath' => '/']);

        $html = $view->render('home', [
            'title'   => 'Collision',
            'content' => 'SHADOWED_MARKER',
        ])->getContent();

        $this->assertStringContainsString('SHADOWED_MARKER', $html);
        $this->assertStringNotContainsString('<h1>Bienvenue</h1>', $html);
    }

    public function testCaptureUsesExtrSkipToProtectInternalTemplatePathVariable(): void
    {
        $view = new View($this->viewsDir, ['user' => null, 'currentPath' => '/']);

        $html = $view->render('home', [
            'title'   => 'Protected',
            'fichier' => '404.php',
        ])->getContent();

        $this->assertStringContainsString('<h1>Bienvenue</h1>', $html);
        $this->assertStringNotContainsString('404 - Page non trouvée', $html);
        $this->assertStringNotContainsString('<meta name="description"', $html);
        $this->assertStringNotContainsString('<meta name="robots"', $html);
    }

    public function testNoindexFalseOmitsRobotsMetaTag(): void
    {
        $view = new View($this->viewsDir, ['user' => null, 'currentPath' => '/']);
        $html = $view->render('home', ['title' => 'Indexable', 'noindex' => false])->getContent();

        $this->assertStringNotContainsString('<meta name="robots"', $html);
    }

    public function testCaptureLeavesOutputBufferOpenWhenTemplateThrows(): void
    {
        // Documente l'absence de try/finally autour de ob_start() dans View::capture()
        $tmpDir = sys_get_temp_dir() . '/datalab_view_err_' . uniqid();
        mkdir($tmpDir, 0700, true);
        file_put_contents($tmpDir . '/boom.php', '<?php echo "partial"; throw new RuntimeException("boom");');
        file_put_contents($tmpDir . '/layout.php', '<?= $content ?>');

        $levelBefore = ob_get_level();
        try {
            $view = new View($tmpDir);
            $caught = false;
            try {
                $view->render('boom');
            } catch (RuntimeException $e) {
                $caught = true;
                $this->assertSame('boom', $e->getMessage());
            }
            $this->assertTrue($caught);
            $this->assertSame($levelBefore + 1, ob_get_level());
        } finally {
            while (ob_get_level() > $levelBefore) {
                ob_end_clean();
            }
            @unlink($tmpDir . '/boom.php');
            @unlink($tmpDir . '/layout.php');
            @rmdir($tmpDir);
        }
    }
}
