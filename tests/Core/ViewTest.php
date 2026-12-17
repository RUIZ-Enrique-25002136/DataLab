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
        // Régression PR #80 : Layout utilise le suffixe « SAE S3 » et ignore $description
        $this->assertStringContainsString('<title>Accueil - SAE S3</title>', $html);
        $this->assertStringNotContainsString('<meta name="description"', $html);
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
        // Régression PR #80 : Layout n'émet plus noindex et 404.php n'a plus de <h1>
        $this->assertStringNotContainsString('<meta name="robots"', $html);
        $this->assertStringContainsString('La page <strong>/absent</strong> n&#039;existe pas', $html);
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
        // Depuis PR #126, l'inscription publique est désactivée : plus de lien /register dans la barre de navigation
        $this->assertStringNotContainsString('href="/register"', $guestHtml);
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
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;@test.fr', $html);
    }

    public function testPassingContentKeyInDataDoesNotShadowComponentView(): void
    {
        // Depuis PR #80, home.php renvoie un Component (Layout) et contourne layout.php
        $view = new View($this->viewsDir, ['user' => null, 'currentPath' => '/']);

        $html = $view->render('home', [
            'title'   => 'Collision',
            'content' => 'SHADOWED_MARKER',
        ])->getContent();

        $this->assertStringContainsString('<h1>Bienvenue</h1>', $html);
        $this->assertStringNotContainsString('SHADOWED_MARKER', $html);
    }

    public function testLegacyStringViewFallsBackToLayoutAndIsShadowedByContentKey(): void
    {
        $tmpDir = sys_get_temp_dir() . '/datalab_view_legacy_' . uniqid();
        mkdir($tmpDir, 0700, true);
        file_put_contents($tmpDir . '/plain.php', '<?php echo "<b>RAW</b>";');
        file_put_contents($tmpDir . '/layout.php', '<?php echo "WRAP[" . $content . "]";');

        try {
            $view = new View($tmpDir);
            $this->assertSame('WRAP[<b>RAW</b>]', $view->render('plain')->getContent());
            // Sur une vue chaîne, $donnees + ['content' => $resultat] écrase encore $resultat
            $this->assertSame('WRAP[SHADOWED]', $view->render('plain', ['content' => 'SHADOWED'])->getContent());
        } finally {
            @unlink($tmpDir . '/plain.php');
            @unlink($tmpDir . '/layout.php');
            @rmdir($tmpDir);
        }
    }

    public function testComponentViewDiscardsEchoedOutputAndLegacyViewIsEscapedByAppLayout(): void
    {
        $tmpDir = sys_get_temp_dir() . '/datalab_view_comp_' . uniqid();
        mkdir($tmpDir, 0700, true);
        file_put_contents($tmpDir . '/comp.php', '<?php echo "NOISE"; return new \\App\\View\\Strong("<em>OK</em>");');
        file_put_contents($tmpDir . '/str.php', '<?php echo "<div>RAW_HTML</div>";');
        copy($this->viewsDir . '/layout.php', $tmpDir . '/layout.php');

        try {
            $view = new View($tmpDir, ['user' => null, 'currentPath' => '/']);

            $compHtml = $view->render('comp', [], 201)->getContent();
            $this->assertSame('<strong>&lt;em&gt;OK&lt;/em&gt;</strong>', $compHtml);
            $this->assertSame(201, $view->render('comp', [], 201)->getStatusCode());

            // Régression PR #80 : src/views/layout.php passe [$content] à Layout, qui échappe le HTML brut
            $strHtml = $view->render('str', ['title' => 'Legacy'])->getContent();
            $this->assertStringContainsString('&lt;div&gt;RAW_HTML&lt;/div&gt;', $strHtml);
            $this->assertStringNotContainsString('<div>RAW_HTML</div>', $strHtml);
        } finally {
            @unlink($tmpDir . '/comp.php');
            @unlink($tmpDir . '/str.php');
            @unlink($tmpDir . '/layout.php');
            @rmdir($tmpDir);
        }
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

    public function testComponentRenderExceptionDoesNotLeakOutputBufferAndNonComponentReturnUsesEcho(): void
    {
        $tmpDir = sys_get_temp_dir() . '/datalab_view_audit_' . uniqid();
        mkdir($tmpDir, 0700, true);
        file_put_contents($tmpDir . '/scalar.php', '<?php echo "ECHOED"; return "RETURNED_IGNORED";');
        file_put_contents($tmpDir . '/throw_render.php', '<?php return new class extends \\App\\View\\Component { public function render(): string { throw new RuntimeException("render-fail"); } };');
        file_put_contents($tmpDir . '/layout.php', '<?php echo "[" . $content . "]";');

        $levelBefore = ob_get_level();
        try {
            $view = new View($tmpDir);
            $this->assertSame('[ECHOED]', $view->render('scalar')->getContent());

            $caught = false;
            try {
                $view->render('throw_render');
            } catch (RuntimeException $e) {
                $caught = true;
                $this->assertSame('render-fail', $e->getMessage());
            }
            $this->assertTrue($caught);
            // ob_get_clean() a déjà été exécuté avant $resultat->render()
            $this->assertSame($levelBefore, ob_get_level());
        } finally {
            while (ob_get_level() > $levelBefore) {
                ob_end_clean();
            }
            @unlink($tmpDir . '/scalar.php');
            @unlink($tmpDir . '/throw_render.php');
            @unlink($tmpDir . '/layout.php');
            @rmdir($tmpDir);
        }
    }

    public function testComponentViewDoesNotRequireLayoutFileToExist(): void
    {
        $tmpDir = sys_get_temp_dir() . '/datalab_view_nolayout_' . uniqid();
        mkdir($tmpDir, 0700, true);
        file_put_contents($tmpDir . '/only.php', '<?php return new \\App\\View\\Strong("ok");');

        try {
            $view = new View($tmpDir);
            $this->assertSame('<strong>ok</strong>', $view->render('only')->getContent());
        } finally {
            @unlink($tmpDir . '/only.php');
            @rmdir($tmpDir);
        }
    }
}
