<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class ViewsRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function activeNavPathProvider(): array
    {
        return [
            'home as guest'     => ['/', false],
            'login as guest'    => ['/login', false],
            'register as guest' => ['/register', false],
            'home as auth'      => ['/', true],
            'members as auth'   => ['/members', true],
            'account as auth'   => ['/account', true],
        ];
    }

    #[DataProvider('activeNavPathProvider')]
    public function testLayoutHighlightsActiveNavigationLink(string $path, bool $authenticated): void
    {
        $user = $authenticated ? ['id' => 1, 'email' => 'nav@example.com'] : null;
        $view = DatabaseTestHelper::createView(['user' => $user, 'currentPath' => $path]);

        $html = $view->render('404', ['title' => 'NavTest', 'path' => $path])->getContent();

        $this->assertMatchesRegularExpression(
            '#href="' . preg_quote($path, '#') . '" class="(?:nav-item|btn-register) active"#',
            $html
        );
        $this->assertStringContainsString('href = "/legal-notice"', $html);
        $this->assertStringContainsString('href = "/sitemap"', $html);
    }

    public function testErrorViews404And405HandleMissingPathVariableGracefully(): void
    {
        $view = DatabaseTestHelper::createView();

        $html404 = $view->render('404', ['title' => 'Not Found'], 404)->getContent();
        $html405 = $view->render('405', ['title' => 'Method Not Allowed'], 405)->getContent();

        $this->assertStringContainsString('404 - Page non trouvée', $html404);
        $this->assertStringContainsString('<code></code>', $html404);
        $this->assertStringContainsString('405 - Méthode non autorisée', $html405);
        $this->assertStringContainsString('<code></code>', $html405);
    }

    public function testSitemapViewEscapesXssInUrlsAndTitles(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/sitemap']);
        $html = $view->render('sitemap', [
            'title' => 'Plan du site',
            'pages' => [
                '/<script>x</script>' => ['title' => '<b>Evil</b>'],
            ],
        ])->getContent();

        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringNotContainsString('<b>Evil</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;Evil&lt;/b&gt;', $html);
    }

    public function testAccountViewHandlesUnknownRoleCodeWithoutWarning(): void
    {
        $user = new User(10, 'weird@example.com', 'hash', true, 99, 'weird_user', '2026-06-01 00:00:00');
        $view = DatabaseTestHelper::createView(['user' => ['id' => 10, 'email' => 'weird@example.com'], 'currentPath' => '/account']);

        $html = $view->render('account', [
            'account'         => $user,
            'errors'          => [],
            'success'         => false,
            'passwordSuccess' => false,
            'title'           => 'Mon compte',
        ])->getContent();

        $this->assertStringContainsString('weird@example.com', $html);
        $this->assertStringNotContainsString('Role : ', $html);
        $this->assertStringNotContainsString('/adminRole', $html);
    }

    public function testAdminRoleViewHandlesEmptyMembersAndLegacyNullLoginAriaLabel(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/adminRole']);

        // Empty list
        $emptyHtml = $view->render('admin_role', [
            'members' => [],
            'page'    => 1,
            'pages'   => 1,
            'total'   => 0,
            'errors'  => [],
            'success' => false,
            'title'   => 'Gestion des rôles',
        ])->getContent();
        $this->assertStringContainsString('0 membre inscrit.', $emptyHtml);
        $this->assertStringContainsString('Aucun membre pour le moment.', $emptyHtml);

        // Legacy member with null login: aria-label falls back to email, cell falls back to Membre n°id
        $legacy = new User(42, 'legacy@example.com', 'hash', true, 2, null, '2026-01-01 00:00:00');
        $legacyHtml = $view->render('admin_role', [
            'members' => [$legacy],
            'page'    => 1,
            'pages'   => 1,
            'total'   => 1,
            'errors'  => [],
            'success' => false,
            'title'   => 'Gestion des rôles',
        ])->getContent();

        $this->assertStringContainsString('Membre n°42', $legacyHtml);
        $this->assertStringContainsString('aria-label="Rôle de legacy@example.com"', $legacyHtml);
        $this->assertStringContainsString('<option value="2" selected>Professeur</option>', $legacyHtml);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $legacyHtml);
    }

    public function testVerifyViewShowsDistinctContentForSuccessAndFailure(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/verify']);

        $okHtml = $view->render('verify', ['success' => true, 'title' => 'Vérification'])->getContent();
        $failHtml = $view->render('verify', ['success' => false, 'title' => 'Vérification'])->getContent();

        $this->assertStringContainsString('Email vérifié', $okHtml);
        $this->assertStringContainsString('href="/login"', $okHtml);
        $this->assertStringContainsString('Lien invalide', $failHtml);
        $this->assertStringContainsString('Retour à l\'accueil', $failHtml);
    }
}
