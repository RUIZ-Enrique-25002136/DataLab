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

    public function testActivateViewRendersSuccessValidFormAndInvalidStates(): void
    {
        $view = DatabaseTestHelper::createView(['currentPath' => '/activate']);

        // État succès
        $okHtml = $view->render('activate', [
            'errors'       => ['Ignorée en cas de succès'],
            'success'      => true,
            'isTokenValid' => false,
            'email'        => '',
            'token'        => '',
            'login'        => '',
            'title'        => 'Activation du compte',
        ])->getContent();
        $this->assertStringContainsString('Votre compte est activé.', $okHtml);
        $this->assertStringContainsString('href="/login"', $okHtml);
        $this->assertStringNotContainsString('action="/activate"', $okHtml);
        $this->assertStringNotContainsString('Ignorée en cas de succès', $okHtml);

        // État formulaire valide avec erreurs et échappement XSS
        $formHtml = $view->render('activate', [
            'errors'       => ['Erreur <b>test</b>'],
            'success'      => false,
            'isTokenValid' => true,
            'email'        => '<b>u@etu.univ-amu.fr</b>',
            'token'        => '"><script>x</script>',
            'login'        => '"><img src=x>',
            'title'        => 'Activation du compte',
        ])->getContent();
        $this->assertStringContainsString('action="/activate"', $formHtml);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $formHtml);
        $this->assertStringContainsString('<strong>&lt;b&gt;u@etu.univ-amu.fr&lt;/b&gt;</strong>', $formHtml);
        $this->assertStringContainsString('Erreur &lt;b&gt;test&lt;/b&gt;', $formHtml);
        $this->assertStringContainsString('pattern="[A-Za-z0-9_\-]{3,30}"', $formHtml);
        $this->assertStringNotContainsString('<script>x</script>', $formHtml);
        $this->assertStringNotContainsString('"><img src=x>', $formHtml);
        // Documente le comportement Input::render() sur type="hidden" : label vide + required
        $this->assertStringContainsString('<label for="token"></label><br>', $formHtml);
        $this->assertStringContainsString('type="hidden" id="token" name="token"', $formHtml);

        // État jeton invalide : $errors est ignoré au profit du message générique
        $invalidHtml = $view->render('activate', [
            'errors'       => ['Session expirée, veuillez réessayer.'],
            'success'      => false,
            'isTokenValid' => false,
            'email'        => '',
            'token'        => '',
            'login'        => '',
            'title'        => 'Activation du compte',
        ])->getContent();
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $invalidHtml);
        $this->assertStringContainsString('href="/login"', $invalidHtml);
        $this->assertStringNotContainsString('Session expirée', $invalidHtml);
        $this->assertStringNotContainsString('action="/activate"', $invalidHtml);
    }

    public function testAdminCreateUserViewRendersEmptyPopulatedAndEscapesXss(): void
    {
        $view = DatabaseTestHelper::createView([
            'user'        => ['id' => 1, 'email' => 'admin@univ-amu.fr'],
            'currentPath' => '/admin/users/new',
        ]);

        // Liste vide + bannières succès/erreur simultanées
        $emptyHtml = $view->render('admin_create_user', [
            'errors'             => ['Err <i>1</i>'],
            'success'            => 'OK <b>1</b>',
            'email'              => '"><script>e</script>',
            'selectedRole'       => 2,
            'allowedDomains'     => ['univ-amu.fr', '<b>bad.fr</b>'],
            'pendingInvitations' => [],
            'title'              => 'Créer un compte',
        ])->getContent();
        $this->assertStringContainsString('href="/account"', $emptyHtml);
        $this->assertStringContainsString('OK &lt;b&gt;1&lt;/b&gt;', $emptyHtml);
        $this->assertStringContainsString('Err &lt;i&gt;1&lt;/i&gt;', $emptyHtml);
        $this->assertStringContainsString('&lt;b&gt;bad.fr&lt;/b&gt;', $emptyHtml);
        $this->assertStringNotContainsString('<script>e</script>', $emptyHtml);
        $this->assertStringContainsString('<option value="2" selected>Professeur</option>', $emptyHtml);
        $this->assertStringContainsString('Invitations en attente (0)', $emptyHtml);
        $this->assertStringContainsString('Aucune invitation en attente.', $emptyHtml);
        // Documente l'absence d'attribut id="role" sur Select alors que <label for="role"> est présent
        $this->assertStringContainsString('<label for="role">Rôle</label>', $emptyHtml);
        $this->assertStringNotContainsString('<select id="role"', $emptyHtml);

        // Liste peuplée : rôle normal, rôle inconnu (fallback Élève), date valide, null ('—'), date non parsable, XSS
        $inv1 = new User(10, 'e1@etu.univ-amu.fr', null, false, 3, null, '2026-01-01 00:00:00', '2026-06-15 14:30:00');
        $inv2 = new User(11, 'e2@univ-amu.fr', null, false, 99, null, '2026-01-01 00:00:00', null);
        $inv3 = new User(12, '<script>i</script>@univ-amu.fr', null, false, 2, null, '2026-01-01 00:00:00', 'not-a-date');

        $popHtml = $view->render('admin_create_user', [
            'errors'             => [],
            'success'            => '',
            'email'              => '',
            'selectedRole'       => 1,
            'allowedDomains'     => ['univ-amu.fr'],
            'pendingInvitations' => [$inv1, $inv2, $inv3],
            'title'              => 'Créer un compte',
        ])->getContent();
        $this->assertStringContainsString('Invitations en attente (3)', $popHtml);
        $this->assertStringContainsString('<td>Admin</td>', $popHtml);
        $this->assertStringContainsString('<td>Professeur</td>', $popHtml);
        $this->assertStringContainsString('15/06/2026 14:30', $popHtml);
        $this->assertStringContainsString('<td>Élève</td>', $popHtml);
        $this->assertStringContainsString('<td class="member-date">—</td>', $popHtml);
        $this->assertStringContainsString('<td class="member-date">not-a-date</td>', $popHtml);
        $this->assertStringNotContainsString('<script>i</script>', $popHtml);
        $this->assertStringContainsString('&lt;script&gt;i&lt;/script&gt;@univ-amu.fr', $popHtml);
        $this->assertSame(3, substr_count($popHtml, 'action="/admin/users/resend"'));
        // 1 formulaire d'invitation + 3 formulaires de renvoi = 4 champs CSRF
        $this->assertSame(4, substr_count($popHtml, 'name="csrf" value="' . Csrf::token() . '"'));
    }

    public function testAdminGroupsViewRendersEmptyPopulatedEscapesXssAndDocumentsHtmlDefects(): void
    {
        $view = DatabaseTestHelper::createView([
            'user'        => ['id' => 1, 'email' => 'admin@univ-amu.fr', 'role' => 3],
            'currentPath' => '/admin/groups',
        ]);

        // État vide + bannières succès vide ('') et erreurs simultanées
        $emptyHtml = $view->render('admin_groups', [
            'groups'          => [],
            'tdGroups'        => [],
            'memberCounts'    => [],
            'students'        => [],
            'studentGroupMap' => [],
            'errors'          => ['Err <i>x</i>'],
            'success'         => '',
            'title'           => 'Gestion des groupes',
        ])->getContent();

        $this->assertStringContainsString('<h1>Gestion des groupes</h1>', $emptyHtml);
        $this->assertStringContainsString('<ul class="alert alert-success"><li></li></ul>', $emptyHtml);
        $this->assertStringContainsString('Err &lt;i&gt;x&lt;/i&gt;', $emptyHtml);
        $this->assertStringContainsString('Groupes existants (0)', $emptyHtml);
        $this->assertStringContainsString('Aucun groupe créé pour le moment.', $emptyHtml);
        $this->assertStringContainsString('Assigner les élèves (0)', $emptyHtml);
        $this->assertStringContainsString('Aucun élève vérifié pour le moment.', $emptyHtml);
        $this->assertStringNotContainsString('finalize_all', $emptyHtml);
        $this->assertSame(1, substr_count($emptyHtml, 'name="csrf" value="' . Csrf::token() . '"'));
        // Défauts HTML documentés : <br></br> et label for="parent-id" orphelin
        $this->assertSame(2, substr_count($emptyHtml, '<br></br>'));
        $this->assertStringContainsString('<label for="parent-id">TD parent (obligatoire pour un TP)</label>', $emptyHtml);
        $this->assertStringNotContainsString('id="parent-id"', $emptyHtml);

        // État peuplé : TD provisoire, TP final rattaché, TP orphelin (parent absent de tdGroups), XSS
        $td = new \App\Models\StudentGroup(1, 'TD <b>1</b>', 'TD', null, 'provisional');
        $tp = new \App\Models\StudentGroup(2, 'TP <script>x</script>', 'TP', 1, 'final');
        $tpOrphan = new \App\Models\StudentGroup(3, 'TP Solo', 'TP', 999, 'provisional');
        $s1 = new User(10, 's1@etu.univ-amu.fr', 'h', true, 1, '<b>eleve1</b>');
        $s2 = new User(11, 's2@etu.univ-amu.fr', 'h', true, 1, 'eleve2');
        $s3 = new User(12, 's3@etu.univ-amu.fr', 'h', true, 1, 'eleve3');

        $popHtml = $view->render('admin_groups', [
            'groups'          => [$td, $tp, $tpOrphan],
            'tdGroups'        => [$td],
            'memberCounts'    => [1 => 12], // 2 et 3 absents -> fallback 0
            'students'        => [$s1, $s2, $s3],
            'studentGroupMap' => [10 => 2, 11 => 9999], // 9999 inexistant, 12 absent -> fallback 0 (Aucun groupe)
            'errors'          => [],
            'success'         => 'Succès <b>ok</b>',
            'title'           => 'Gestion des groupes',
        ])->getContent();

        $this->assertStringContainsString('Succès &lt;b&gt;ok&lt;/b&gt;', $popHtml);
        $this->assertStringNotContainsString('<script>x</script>', $popHtml);
        $this->assertStringContainsString('TD &lt;b&gt;1&lt;/b&gt;', $popHtml);
        $this->assertStringContainsString('TP &lt;script&gt;x&lt;/script&gt;', $popHtml);
        $this->assertStringContainsString('&lt;b&gt;eleve1&lt;/b&gt;', $popHtml);
        $this->assertStringContainsString('Groupes existants (3)', $popHtml);
        $this->assertStringContainsString('Assigner les élèves (3)', $popHtml);
        $this->assertStringContainsString('Passer définitif', $popHtml);
        $this->assertStringContainsString('Repasser provisoire', $popHtml);
        $this->assertStringContainsString('<td>12</td>', $popHtml);
        $this->assertStringContainsString('<td>0</td>', $popHtml);
        $this->assertStringContainsString('<td>—</td>', $popHtml);
        $this->assertStringContainsString('<option value="2" selected>TP &lt;script&gt;x&lt;/script&gt; (TP - TD &lt;b&gt;1&lt;/b&gt;)</option>', $popHtml);
        $this->assertStringContainsString('<option value="3">TP Solo (TP)</option>', $popHtml);
        $this->assertStringContainsString('<option value="0" selected>Aucun groupe</option>', $popHtml);
        // Défaut HTML documenté : Tag('input') ferme la balise void <input ...></input>
        $this->assertStringContainsString('<input type="hidden" name="status" value="final"></input>', $popHtml);
        $this->assertStringContainsString('<input type="hidden" name="status" value="provisional"></input>', $popHtml);
        // CSRF : 1 création + 1 finalize_all + 2*3 (status + delete) + 3 (assign) = 11
        $this->assertSame(11, substr_count($popHtml, 'name="csrf" value="' . Csrf::token() . '"'));
        // 3 options sélectionnées : parent_id=0 (création), group_id=2 (s1), group_id=0 (s3) ; s2 pointe vers 9999 inexistant
        $this->assertSame(3, substr_count($popHtml, ' selected>'));
    }
}
