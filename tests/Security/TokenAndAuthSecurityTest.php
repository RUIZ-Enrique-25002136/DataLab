<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AuthController;
use App\Controller\MemberController;
use App\Controller\PasswordController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\MailSpy;
use Tests\Support\SessionSpy;

/**
 * Tests de sécurité adversariaux vérifiant les comportements actuels et documentant
 * les risques de sécurité identifiés sur `main`.
 */
final class TokenAndAuthSecurityTest extends TestCase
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

    public function testSharedVerifyTokenColumnAllowsCrossPurposeTokenConfusion(): void
    {
        // Documente une vulnérabilité de conception : email verification et password reset partagent `verify_token`
        $verifyToken = str_repeat('a9', 32);
        $this->repo->create('unverified@example.com', 'unv_user', 'InitialPass1', $verifyToken);

        // Un jeton d'inscription permet de réinitialiser le mot de passe via PasswordController::reset()
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $pwdCtrl = new PasswordController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/reset-password']));
        $resp = $pwdCtrl->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => $verifyToken,
            'password'     => 'HijackedPass9',
            'confirmation' => 'HijackedPass9',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $this->assertStringContainsString('Mot de passe réinitialisé', $resp->getContent());
        $user = $this->repo->findByEmail('unverified@example.com');
        $this->assertNotNull($user);
        $this->assertTrue($user->verifyPassword('HijackedPass9'));
        $this->assertFalse($user->verified);

        // Inversement (corrigé par PR #126) : setToken() exige désormais verified = TRUE
        $resetToken = str_repeat('b8', 32);
        $this->assertFalse($this->repo->setToken('unverified@example.com', $resetToken));
        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/verify']));
        $respVerify = $authCtrl->verify(new Request(['token' => $resetToken], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify']));

        $this->assertStringContainsString('Lien invalide', $respVerify->getContent());
        $this->assertFalse($this->repo->findByEmail('unverified@example.com')?->verified);
    }

    public function testActivationTokenIsIsolatedFromVerifyAndResetEndpoints(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        $this->repo->createInvited('iso@etu.univ-amu.fr', 1, $tokenHash, $future);

        // Ni le jeton brut ni son empreinte SHA-256 ne fonctionnent sur /verify ou /reset-password
        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/verify']));
        $pwdCtrl = new PasswordController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/reset-password']));
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        foreach ([$rawToken, $tokenHash] as $candidate) {
            $rVer = $authCtrl->verify(new Request(['token' => $candidate], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify']));
            $this->assertStringContainsString('Lien invalide', $rVer->getContent());

            $rRes = $pwdCtrl->reset(new Request([], [
                'csrf'         => $csrf,
                'token'        => $candidate,
                'password'     => 'HijackedPass9',
                'confirmation' => 'HijackedPass9',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));
            $this->assertStringContainsString('Lien invalide', $rRes->getContent());
        }

        // Un verify_token classique ne fonctionne pas sur /activate
        $verifyTok = str_repeat('c7', 32);
        $this->repo->create('legacy@example.com', 'leg_iso', 'InitialPass1', $verifyTok);
        $rAct = $authCtrl->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $verifyTok,
            'login'        => 'hijack_login',
            'password'     => 'HijackedPass9',
            'confirmation' => 'HijackedPass9',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rAct->getContent());
        $this->assertFalse($this->repo->findByEmail('iso@etu.univ-amu.fr')?->verified);
        $this->assertFalse($this->repo->findByEmail('legacy@example.com')?->verified);
    }

    public function testLogoutAcceptsGetWithoutCsrfProtection(): void
    {
        // Documente la vulnérabilité Logout CSRF (GET /logout et POST /logout sans vérification CSRF)
        $_SESSION['user'] = ['id' => 1, 'email' => 'victim@example.com'];
        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/logout']));

        $response = $authCtrl->logout(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/logout']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $_SESSION);
        $this->assertSame(1, SessionSpy::$destroyed);
    }

    public function testLoginAcceptsCredentialsFromQueryStringOnPostDueToRequestGetFallback(): void
    {
        // Documente le fait que Request::get() retombe sur $_GET même lors d'un POST
        DatabaseTestHelper::insertUser($this->pdo, 'leak@example.com', 'leak_user', 'SecretPass1', verified: true);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/login']));
        $response = $authCtrl->login(new Request(
            get: ['email' => 'leak@example.com', 'password' => 'SecretPass1'],
            post: ['csrf' => $csrf],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login?email=leak@example.com&password=SecretPass1']
        ));

        $this->assertStringContainsString('Connexion réussie.', $response->getContent());
        $this->assertSame('leak@example.com', $_SESSION['user']['email'] ?? null);
    }

    public function testMemberControllerDoesNotCheckDatabaseForDeletedSessionUser(): void
    {
        // Documente l'incohérence : /members vérifie uniquement $_SESSION['user'] sans findById()
        $_SESSION['user'] = ['id' => 999999, 'email' => 'deleted@example.com'];
        $memberCtrl = new MemberController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/members']));

        $response = $memberCtrl->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAdminCanCurrentlyModifyUnverifiedUserRoleViaDirectPost(): void
    {
        // Documente le fait qu'AdminController::adminRole() ne vérifie pas $targetUser->verified
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $unverifiedId = DatabaseTestHelper::insertUser($this->pdo, 'unv@example.com', 'unv_target', 'Pass1234', verified: false, role: 1);

        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/adminRole']));
        $response = $adminCtrl->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $unverifiedId,
            'role'    => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Le rôle a été mis à jour.', $response->getContent());
        $this->assertSame(2, $this->repo->findById($unverifiedId)?->role);
    }

    public function testUnverifiedAccountWithWrongPasswordDoesNotLeakVerificationStatus(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'unv@example.com', 'unv', 'RightPass1', verified: false);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/login']));
        $response = $authCtrl->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'unv@example.com',
            'password' => 'WrongPass9',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $html = $response->getContent();
        $this->assertStringContainsString('Email ou mot de passe incorrect.', $html);
        $this->assertStringNotContainsString('Veuillez confirmer votre email', $html);
    }

    public function testAdminInviteAndResendIgnoreMailReturnValueWhenMailFails(): void
    {
        // Documente le fait que mail() === false n'est pas vérifié dans AdminController::createUser() / resendInvitation()
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_m', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        MailSpy::$returnValue = false;
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/admin/users/new']));
        $rCreate = $adminCtrl->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => 'mailfail@etu.univ-amu.fr',
            'role'  => '1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));

        $this->assertStringContainsString('Invitation envoyée à mailfail@etu.univ-amu.fr.', $rCreate->getContent());
        $invited = $this->repo->findByEmail('mailfail@etu.univ-amu.fr');
        $this->assertNotNull($invited);

        $rResend = $adminCtrl->resendInvitation(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $invited->id,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Nouveau lien d&#039;activation envoyé à mailfail@etu.univ-amu.fr.', $rResend->getContent());
        $this->assertCount(2, MailSpy::$sent);
    }

    public function testAdminCanDeleteOwnAccountEvenAsSoleAdmin(): void
    {
        // Documente l'absence de garde empêchant la suppression du dernier administrateur
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'soleadmin@example.com', 'sole_admin', 'AdminPass1', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'soleadmin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $accountCtrl = new AccountController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/account']));
        $response = $accountCtrl->delete(new Request([], [
            'csrf'     => $csrf,
            'password' => 'AdminPass1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($this->repo->findById($adminId));
    }

    public function testPasswordLengthUsesByteCountStrlenAndBcryptTruncatesAt72Bytes(): void
    {
        // 4 caractères accentués = 8 octets UTF-8 -> passe strlen() >= 8
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $fourAccentChars = 'éééé';
        $this->assertSame(4, mb_strlen($fourAccentChars, 'UTF-8'));
        $this->assertSame(8, strlen($fourAccentChars));

        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('utf8pwd@etu.univ-amu.fr', 1, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));

        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/activate']));
        $resp = $authCtrl->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => 'utf8_user',
            'password'     => $fourAccentChars,
            'confirmation' => $fourAccentChars,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Votre compte est activé.', $resp->getContent());

        // Bcrypt tronque silencieusement au-delà de 72 octets
        $prefix72 = str_repeat('A', 72);
        $this->repo->create('long@example.com', 'long_user', $prefix72 . '1', 'tok_long');
        $longUser = $this->repo->findByEmail('long@example.com');
        $this->assertNotNull($longUser);
        $this->assertTrue($longUser->verifyPassword($prefix72 . '2'));
    }

    public function testUnverifiedAdminWithActiveSessionCanAccessAdminRolePage(): void
    {
        // Documente qu'AdminController::adminRole() ne vérifie pas $admin->verified
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'unvadmin@example.com', 'unv_admin', 'Pass1234', verified: false, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'unvadmin@example.com'];

        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/adminRole']));
        $resp = $adminCtrl->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('0 membres inscrits.', $resp->getContent());

        // Même absence de garde sur createUser() et resendInvitation()
        $rNew = $adminCtrl->createUser(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertSame(200, $rNew->getStatusCode());
    }

    public function testResendInvitationTargetsLegacyUnverifiedUserAndActivationLeavesVerifyTokenIntact(): void
    {
        // Documente deux anomalies PR #126 :
        // 1. resendInvitation() ne vérifie pas que le compte avait un activation_token (cible tout non vérifié)
        // 2. activateAccount() ne remet pas verify_token à NULL
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_l', 'Pass1234', verified: true, role: 3);
        $legacyVerifyTok = str_repeat('d5', 32);
        $legacyId = DatabaseTestHelper::insertUser($this->pdo, 'legacy@univ-amu.fr', 'legacy_old', 'OldPass123', verified: false, verifyToken: $legacyVerifyTok);

        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $adminCtrl = new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/admin/users/resend']));
        $rResend = $adminCtrl->resendInvitation(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $legacyId,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Nouveau lien d&#039;activation envoyé', $rResend->getContent());

        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertSame(1, preg_match('#token=([0-9a-f]{64})#', $mail['message'], $m));

        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/activate']));
        $rAct = $authCtrl->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $m[1],
            'login'        => 'legacy_new',
            'password'     => 'NewPass123',
            'confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Votre compte est activé.', $rAct->getContent());
        $this->assertTrue($this->repo->tokenExists($legacyVerifyTok));
    }

    public function testActivateAcceptsTokenFromQueryStringOnPost(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('qs@etu.univ-amu.fr', 1, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $authCtrl = new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/activate']));
        $resp = $authCtrl->activate(new Request(
            get: ['token' => $rawToken],
            post: ['csrf' => $csrf, 'login' => 'qs_user', 'password' => 'ValidPass123', 'confirmation' => 'ValidPass123'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate?token=' . $rawToken]
        ));
        $this->assertStringContainsString('Votre compte est activé.', $resp->getContent());
    }
}
