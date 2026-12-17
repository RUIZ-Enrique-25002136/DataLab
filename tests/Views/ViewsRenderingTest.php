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
        $this->assertStringContainsString('href="/legal-notice"', $html);
        $this->assertStringContainsString('href="/sitemap"', $html);
    }

    public function testErrorViews404And405HandleMissingPathVariableGracefully(): void
    {
        $view = DatabaseTestHelper::createView();

        $html404 = $view->render('404', ['title' => 'Not Found'], 404)->getContent();
        $html405 = $view->render('405', ['title' => 'Method Not Allowed'], 405)->getContent();

        $this->assertStringContainsString('La page <strong></strong> n&#039;existe pas', $html404);
        $this->assertStringContainsString('Retour a l&#039;acceuil', $html404);
        $this->assertStringContainsString('La page <strong></strong> existe, mais pas pour ce type de requête.', $html405);
        $this->assertStringContainsString('Retour a l&#039;acceuil', $html405);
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
        $this->assertStringNotContainsString('account-info-label">Rôle<', $html);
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
        $this->assertStringContainsString('0 membres inscrits.', $emptyHtml);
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
        $this->assertStringContainsString('Retour a l&#039;acceuil', $failHtml);
    }

    public function testRegisterSuccessHidesFormAndRegisterPatternContainsDotMismatch(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/register']);

        $okHtml = $view->render('register', ['success' => true, 'errors' => [], 'title' => 'Inscription'])->getContent();
        $this->assertStringContainsString('Inscription réussie.', $okHtml);
        $this->assertStringContainsString('Veuillez vérifier votre email.', $okHtml);
        $this->assertStringNotContainsString('action="/register"', $okHtml);

        $formHtml = $view->render('register', ['success' => false, 'errors' => ['Err'], 'title' => 'Inscription'])->getContent();
        $this->assertStringContainsString('<li>Err</li>', $formHtml);
        // Documente l'écart entre le pattern HTML5 de register.php et User::isValidLogin() (qui interdit '.')
        $this->assertStringContainsString('pattern="[a-zA-Z0-9._-]{3,30}"', $formHtml);
    }

    public function testResetPasswordViewDocumentsIndexedRequiredAttributeAndNestedParagraphs(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/reset-password']);

        $html = $view->render('reset_password', [
            'success'      => false,
            'errors'       => ['Mot de passe trop court'],
            'isTokenValid' => true,
            'token'        => 'tok_abc',
            'title'        => 'Reset',
        ])->getContent();

        // Documente le bug PR #80 : ["required"] est rendu comme 0="required" et <p><p> est imbriqué
        $this->assertStringContainsString('required 0="required"', $html);
        $this->assertStringContainsString('<p><p>', $html);
        $this->assertStringContainsString('<li>Mot de passe trop court</li>', $html);

        // Avec isTokenValid=false, les erreurs ne sont pas affichées
        $invalidHtml = $view->render('reset_password', [
            'success'      => false,
            'errors'       => ['Erreur ignorée'],
            'isTokenValid' => false,
            'token'        => '',
            'title'        => 'Reset',
        ])->getContent();
        $this->assertStringContainsString('<p>Lien invalide</p>', $invalidHtml);
        $this->assertStringNotContainsString('Erreur ignorée', $invalidHtml);
    }

    public function testForgotPasswordSuccessAndErrorAndLoginNestedParagraphs(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/forgot-password']);

        // forgot_password.php affiche les erreurs même quand $success vaut true
        $forgotBoth = $view->render('forgot_password', [
            'success' => true,
            'errors'  => ['Avertissement'],
            'title'   => 'Oubli',
        ])->getContent();
        $this->assertStringContainsString('Si cet email existe', $forgotBoth);
        $this->assertStringContainsString('<li>Avertissement</li>', $forgotBoth);

        // login.php : $success=true masque les erreurs et le formulaire ; $success=false imbrique <p><p>
        $loginOk = $view->render('login', [
            'success' => true,
            'errors'  => ['Ignorée'],
            'title'   => 'Connexion',
        ])->getContent();
        $this->assertStringContainsString('Connexion réussie. Redirection...', $loginOk);
        $this->assertStringNotContainsString('Ignorée', $loginOk);

        $loginForm = $view->render('login', [
            'success' => false,
            'errors'  => ['Invalide'],
            'title'   => 'Connexion',
        ])->getContent();
        $this->assertStringContainsString('<p><p>', $loginForm);
        $this->assertStringContainsString('<li>Invalide</li>', $loginForm);
    }

    public function testAdminRoleMiddlePaginationAndUnknownMemberRoleSelection(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/adminRole']);
        $unknown = new User(9, 'u9@example.com', 'hash', true, 99, 'u9', '2026-01-01 00:00:00');

        $html = $view->render('admin_role', [
            'members' => [$unknown],
            'page'    => 2,
            'pages'   => 3,
            'total'   => 25,
            'errors'  => ['Note'],
            'success' => true,
            'title'   => 'Admin',
        ])->getContent();

        $this->assertStringContainsString('Le rôle a été mis à jour.', $html);
        $this->assertStringContainsString('<li>Note</li>', $html);
        $this->assertStringContainsString('href="/adminRole?page=1"', $html);
        $this->assertStringContainsString('href="/adminRole?page=3"', $html);
        $this->assertStringContainsString('Page 2 sur 3', $html);
        $this->assertStringNotContainsString(' selected>', $html);
    }

    public function testAccountViewAllowsOmittedPasswordSuccessAndBothBannersTogether(): void
    {
        $user = new User(11, 'acc@example.com', 'hash', true, 1, 'acc_u', '2026-06-01 00:00:00');
        $view = DatabaseTestHelper::createView(['user' => ['id' => 11, 'email' => 'acc@example.com'], 'currentPath' => '/account']);

        $omitted = $view->render('account', [
            'account' => $user,
            'errors'  => [],
            'success' => false,
            'title'   => 'Mon compte',
        ])->getContent();
        $this->assertStringNotContainsString('Votre mot de passe a été modifié.', $omitted);

        $both = $view->render('account', [
            'account'         => $user,
            'errors'          => [],
            'success'         => true,
            'passwordSuccess' => true,
            'title'           => 'Mon compte',
        ])->getContent();
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $both);
        $this->assertStringContainsString('Votre mot de passe a été modifié.', $both);
    }

    public function testLegalNoticeRendersAllSectionsAndDocumentsSpacingRegression(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/legal-notice']);
        $html = $view->render('legal_notice', ['title' => 'Mentions légales'])->getContent();

        $this->assertStringContainsString('1. Présentation du site', $html);
        $this->assertStringContainsString('7. Avertissement &amp; limitation de responsabilité', $html);
        $this->assertStringContainsString('https://www.alwaysdata.com', $html);
        $this->assertStringContainsString('https://icons8.com', $html);
        // Documente la perte d'espaces/retours à la ligne lors de la migration vers Paragraph/Card
        $this->assertStringContainsString('Technologie(<strong>BUT</strong>)', $html);
        $this->assertStringContainsString('492 893 490Siège social', $html);
    }
}
