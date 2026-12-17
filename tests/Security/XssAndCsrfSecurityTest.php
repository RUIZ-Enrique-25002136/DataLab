<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AdminGroupController;
use App\Controller\AuthController;
use App\Controller\HomeController;
use App\Controller\MemberController;
use App\Controller\PasswordController;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\Router;
use App\Models\GroupRepository;
use App\Models\UserRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\MailSpy;

final class XssAndCsrfSecurityTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repo;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo(bufferedSelect: true);
        $this->repo = new UserRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testLoginEscapesXssInPrefilledEmail(): void
    {
        $payload = '"><script>alert("login")</script>@bad';
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $controller = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/login']));
        $html = $controller->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => $payload,
            'password' => 'Pass1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']))->getContent();

        $this->assertStringNotContainsString('<script>alert("login")</script>', $html);
        // Régression PR #80 : login.php ne réinjecte plus la valeur saisie dans l'input
        $this->assertStringContainsString('name="email" value=""', $html);
    }

    public function testActivateAndAdminInviteEscapeXssInPrefilledAndStoredFields(): void
    {
        // Admin createUser : échappement de l'email saisi, des domaines autorisés et des invitations stockées
        DatabaseTestHelper::loadEnv("ALLOWED_EMAIL_DOMAINS=\"univ-amu.fr,<script>d</script>\"\n");
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_x', 'Pass1234', verified: true, role: 3);
        DatabaseTestHelper::insertUser(
            $this->pdo,
            '"><img src=x onerror=alert(9)>@univ-amu.fr',
            null,
            null,
            verified: false,
            activationToken: hash('sha256', 'xss_inv'),
            activationExpiresAt: '2099-01-01 00:00:00',
        );
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $emailPayload = '"><img src=x onerror=alert(1)>';
        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/admin/users/new']));
        $adminHtml = $adminCtrl->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => $emailPayload,
            'role'  => '1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']))->getContent();

        $this->assertStringNotContainsString($emailPayload, $adminHtml);
        $this->assertStringNotContainsString('<script>d</script>', $adminHtml);
        $this->assertStringNotContainsString('onerror=alert(9)>', $adminHtml);
        $this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $adminHtml);
        $this->assertStringContainsString('&lt;script&gt;d&lt;/script&gt;', $adminHtml);

        // Activate : échappement du token caché, de l'email stocké et du login pré-rempli
        $xssToken = '"><script>alert("act")</script>';
        $xssEmail = '<b>xss</b>@etu.univ-amu.fr';
        DatabaseTestHelper::insertUser(
            $this->pdo,
            $xssEmail,
            null,
            null,
            verified: false,
            activationToken: hash('sha256', $xssToken),
            activationExpiresAt: '2099-01-01 00:00:00',
        );
        $loginPayload = '<script>alert("reg")</script>';
        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/activate']));
        $actHtml = $authCtrl->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $xssToken,
            'login'        => $loginPayload,
            'password'     => '1234',
            'confirmation' => '1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']))->getContent();

        $this->assertStringNotContainsString($xssToken, $actHtml);
        $this->assertStringNotContainsString($xssEmail, $actHtml);
        $this->assertStringNotContainsString($loginPayload, $actHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;reg&quot;)&lt;/script&gt;', $actHtml);
        $this->assertStringContainsString('&lt;b&gt;xss&lt;/b&gt;@etu.univ-amu.fr', $actHtml);
    }

    public function testResetPasswordEscapesXssInHiddenTokenField(): void
    {
        $xssToken = '"><script>alert("tok")</script>';
        DatabaseTestHelper::insertUser($this->pdo, 'tok@example.com', 'tokuser', 'Pass1234', verifyToken: $xssToken);

        $controller = new PasswordController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/reset-password']));
        $html = $controller->reset(new Request(['token' => $xssToken], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password']))->getContent();

        $this->assertStringNotContainsString('<script>alert("tok")</script>', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(&quot;tok&quot;)&lt;/script&gt;', $html);
    }

    public function testAccountMembersAndAdminViewsEscapeStoredXssPayloads(): void
    {
        $xssEmail = '"><script>alert("email")</script>@example.com';
        $xssLogin = '<svg/onload=alert("login")>';

        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin_clean', 'Pass1234', verified: true, role: 3);
        $xssId = DatabaseTestHelper::insertUser($this->pdo, $xssEmail, $xssLogin, 'Pass1234', verified: true, role: 1);

        // Account page for user containing XSS strings in DB
        $_SESSION['user'] = ['id' => $xssId, 'email' => $xssEmail];
        $accountHtml = (new AccountController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/account'])))
            ->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']))
            ->getContent();

        $this->assertStringNotContainsString($xssEmail, $accountHtml);
        $this->assertStringNotContainsString($xssLogin, $accountHtml);
        $this->assertStringContainsString('&lt;svg/onload=alert(&quot;login&quot;)&gt;', $accountHtml);

        // Members page
        $membersHtml = (new MemberController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/members'])))
            ->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))
            ->getContent();

        $this->assertStringNotContainsString($xssLogin, $membersHtml);
        $this->assertStringContainsString('&lt;svg/onload=alert(&quot;login&quot;)&gt;', $membersHtml);

        // Admin role page (including aria-label attribute)
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $adminHtml = (new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/adminRole'])))
            ->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']))
            ->getContent();

        $this->assertStringNotContainsString($xssEmail, $adminHtml);
        $this->assertStringNotContainsString($xssLogin, $adminHtml);
        $this->assertStringContainsString('aria-label="Rôle de &lt;svg/onload=alert(&quot;login&quot;)&gt;"', $adminHtml);
    }

    public function testPasswordsAreUniquelySaltedAndNeverExposedInHtmlOrDatabasePlaintext(): void
    {
        $plain = 'SuperSecretPass#2026!';
        $this->repo->create('u1@example.com', 'user_one', $plain, 'tok1');
        $this->repo->create('u2@example.com', 'user_two', $plain, 'tok2');

        $u1 = $this->repo->findByEmail('u1@example.com');
        $u2 = $this->repo->findByEmail('u2@example.com');
        $this->assertNotNull($u1);
        $this->assertNotNull($u2);

        $this->assertNotSame($plain, $u1->passwordHash);
        $this->assertNotSame($u1->passwordHash, $u2->passwordHash);
        $this->assertStringStartsWith('$2y$', $u1->passwordHash);

        // Account page must never leak password hash or plaintext
        $_SESSION['user'] = ['id' => $u1->id, 'email' => $u1->email];
        $html = (new AccountController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/account'])))
            ->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']))
            ->getContent();

        $this->assertStringNotContainsString($plain, $html);
        $this->assertStringNotContainsString($u1->passwordHash, $html);
    }

    public function testEndToEndUserLifecycleThroughRouterAndRealRoutes(): void
    {
        $routes = require dirname(__DIR__, 2) . '/config/routes.php';

        $dispatch = function (Request $request) use ($routes): \App\Core\Response {
            $view = DatabaseTestHelper::createView([
                'user'        => $_SESSION['user'] ?? null,
                'currentPath' => $request->getPath(),
            ]);
            $factories = [
                HomeController::class     => fn() => new HomeController($view),
                AuthController::class     => fn() => new AuthController($this->repo, $view),
                PasswordController::class => fn() => new PasswordController($this->repo, $view),
                AccountController::class  => fn() => new AccountController($this->repo, $view),
                MemberController::class   => fn() => new MemberController($this->repo, $view),
                AdminController::class    => fn() => new AdminController($this->repo, $view),
            ];
            return (new Router($routes, $factories, $view))->dispatch($request);
        };

        // 0. /register redirige vers /login (inscription publique désactivée)
        $rRegRedirect = $dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/register']));
        $this->assertSame(302, $rRegRedirect->getStatusCode());
        $this->assertSame('/login', $rRegRedirect->getHeaders()['Location'] ?? null);

        // 1. Un administrateur invite l'utilisateur via POST /admin/users/new
        DatabaseTestHelper::loadEnv("SITE_URL=https://datalab.test/\nALLOWED_EMAIL_DOMAINS=univ-amu.fr,etu.univ-amu.fr\n");
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_e2e', 'AdminPass1', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rInvite = $dispatch(new Request([], [
            'csrf'  => $csrf,
            'email' => 'journey@etu.univ-amu.fr',
            'role'  => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertSame(200, $rInvite->getStatusCode());
        $this->assertStringContainsString('Invitation envoyée à journey@etu.univ-amu.fr.', $rInvite->getContent());

        $firstMail = MailSpy::last();
        $this->assertNotNull($firstMail);
        $this->assertSame(1, preg_match('#https://datalab\.test/activate\?token=([0-9a-f]{64})#', $firstMail['message'], $m1));
        $firstToken = $m1[1];

        // 1b. Renvoi d'invitation : l'ancien jeton est invalidé
        $invited = $this->repo->findByEmail('journey@etu.univ-amu.fr');
        $this->assertNotNull($invited);
        $rResend = $dispatch(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $invited->id,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Nouveau lien d&#039;activation envoyé', $rResend->getContent());

        $secondMail = MailSpy::last();
        $this->assertNotNull($secondMail);
        $this->assertSame(1, preg_match('#token=([0-9a-f]{64})#', $secondMail['message'], $m2));
        $activeToken = $m2[1];
        $this->assertNotSame($firstToken, $activeToken);

        // Déconnexion de l'admin avant l'activation
        $_SESSION = [];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // 2. Ancien jeton rejeté, nouveau jeton accepté sur GET puis POST /activate
        $rOld = $dispatch(new Request(['token' => $firstToken], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/activate?token=' . $firstToken]));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rOld->getContent());

        $rGetAct = $dispatch(new Request(['token' => $activeToken], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/activate?token=' . $activeToken]));
        $this->assertSame(200, $rGetAct->getStatusCode());
        $this->assertStringContainsString('journey@etu.univ-amu.fr', $rGetAct->getContent());

        $rAct = $dispatch(new Request([], [
            'csrf'         => $csrf,
            'token'        => $activeToken,
            'login'        => 'journey_user',
            'password'     => 'InitialPass1',
            'confirmation' => 'InitialPass1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertSame(200, $rAct->getStatusCode());
        $this->assertStringContainsString('Votre compte est activé.', $rAct->getContent());
        $this->assertSame(2, $this->repo->findByEmail('journey@etu.univ-amu.fr')?->role);

        // 3. Login
        $rLogin = $dispatch(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'journey@etu.univ-amu.fr',
            'password' => 'InitialPass1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));
        $this->assertStringContainsString('Connexion réussie.', $rLogin->getContent());
        $this->assertSame('journey@etu.univ-amu.fr', $_SESSION['user']['email'] ?? null);
        $this->assertSame(2, $_SESSION['user']['role'] ?? null);

        // 4. Access /members and /account
        $rMembers = $dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']));
        $this->assertSame(200, $rMembers->getStatusCode());
        $this->assertStringContainsString('journey_user', $rMembers->getContent());

        // 5. Update login via POST /account
        $rUpdLogin = $dispatch(new Request([], [
            'csrf'  => $csrf,
            'login' => 'journey_v2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $rUpdLogin->getContent());

        // 6. Update password via POST /account/password
        $rUpdPwd = $dispatch(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'InitialPass1',
            'new_password'          => 'UpdatedPass2',
            'password_confirmation' => 'UpdatedPass2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Votre mot de passe a été modifié.', $rUpdPwd->getContent());

        // 7. Logout via POST /logout
        $rLogout = $dispatch(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/logout']));
        $this->assertSame(302, $rLogout->getStatusCode());
        $this->assertSame([], $_SESSION);

        // 8. Request password reset via POST /forgot-password
        $csrf2 = Csrf::token();
        $_POST['csrf'] = $csrf2;
        $rForgot = $dispatch(new Request([], [
            'csrf'  => $csrf2,
            'email' => 'journey@etu.univ-amu.fr',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
        $this->assertStringContainsString('Si cet email existe', $rForgot->getContent());

        $resetMail = MailSpy::last();
        $this->assertNotNull($resetMail);
        $this->assertSame(1, preg_match('#token=([0-9a-f]{64})#', $resetMail['message'], $m3));
        $resetToken = $m3[1];

        // 9. Reset password via POST /reset-password
        $rReset = $dispatch(new Request([], [
            'csrf'         => $csrf2,
            'token'        => $resetToken,
            'password'     => 'RecoveredPass3',
            'confirmation' => 'RecoveredPass3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));
        $this->assertStringContainsString('Mot de passe réinitialisé', $rReset->getContent());

        // 10. Login with recovered password & delete account
        $rLogin2 = $dispatch(new Request([], [
            'csrf'     => $csrf2,
            'email'    => 'journey@etu.univ-amu.fr',
            'password' => 'RecoveredPass3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));
        $this->assertStringContainsString('Connexion réussie.', $rLogin2->getContent());

        $rDelete = $dispatch(new Request([], [
            'csrf'     => $csrf2,
            'password' => 'RecoveredPass3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
        $this->assertSame(302, $rDelete->getStatusCode());
        $this->assertSame('/', $rDelete->getHeaders()['Location'] ?? null);
        $this->assertNull($this->repo->findByEmail('journey@etu.univ-amu.fr'));
    }

    public function testAdminGroupsCrossControllerRolePromotionAndStaleSessionNav(): void
    {
        $groups = new GroupRepository($this->pdo);
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'adm_g', 'AdminPass1', verified: true, role: 3);
        $stuId = DatabaseTestHelper::insertUser($this->pdo, 'stu@etu.univ-amu.fr', 'stu_g', 'StuPass123', verified: true, role: 1);
        $tdId = $groups->create('TD "1" <x>', 'TD');
        $groups->assignStudent($stuId, $tdId);

        // Promouvoir l'élève en professeur via /adminRole ne supprime pas son appartenance dans group_members
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr', 'role' => 3];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/adminRole']));
        $adminCtrl->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $stuId,
            'role'    => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertSame(2, $this->repo->findById($stuId)?->role);
        // Documente l'anomalie : l'ancien élève reste dans group_members et est toujours compté dans countMembers()
        $this->assertSame(1, $groups->countMembers($tdId));

        // Et côté AdminGroupController, il n'est plus retirable via POST /admin/groups/assign car role !== ROLE_STUDENT !
        $groupCtrl = new AdminGroupController($this->repo, $groups, DatabaseTestHelper::createView(['currentPath' => '/admin/groups']));
        $rRemove = $groupCtrl->assignStudent(new Request([], [
            'csrf'     => $csrf,
            'user_id'  => (string) $stuId,
            'group_id' => '0',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/groups/assign']));
        $this->assertStringContainsString('Élève introuvable.', $rRemove->getContent());
        $this->assertSame(1, $groups->countMembers($tdId));

        // Et dans Layout, si un admin est rétrogradé en BDD sans renouveler sa session, le lien reste affiché dans la nav
        // mais GET /admin/groups le rejette côté serveur (302 /)
        $this->repo->updateRole($adminId, 1);
        $homeCtrl = new HomeController(DatabaseTestHelper::createView(['user' => $_SESSION['user'], 'currentPath' => '/']));
        $this->assertStringContainsString('href="/admin/groups"', $homeCtrl->index(new Request([], [], ['REQUEST_URI' => '/']))->getContent());
        $rBlocked = $groupCtrl->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']));
        $this->assertSame(302, $rBlocked->getStatusCode());
        $this->assertSame('/', $rBlocked->getHeaders()['Location'] ?? null);
    }
}
