<?php

declare(strict_types=1);

use App\Controller\AuthController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\MailSpy;
use Tests\Support\SessionSpy;

final class AuthControllerTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repo;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo();
        $this->repo = new UserRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    private function makeController(string $currentPath = '/login'): AuthController
    {
        return new AuthController($this->repo, DatabaseTestHelper::createView(['currentPath' => $currentPath]));
    }

    public function testLoginFormRendersCsrfTokenAndInputs(): void
    {
        $response = $this->makeController('/login')->loginForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/login']));
        $html = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<h1>Connexion</h1>', $html);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html);
        $this->assertStringContainsString('href="/forgot-password"', $html);
    }

    public function testLoginRejectsInvalidCsrfToken(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234', verified: true);
        Csrf::token();
        $_POST['csrf'] = 'wrong-token';

        $post = ['csrf' => 'wrong-token', 'email' => 'alice@example.com', 'password' => 'Secret1234'];
        $response = $this->makeController()->login(new Request([], $post, ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $response->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);
        $this->assertSame([], SessionSpy::$regenerated);
    }

    public function testLoginRejectsInvalidEmailFormat(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $post = ['csrf' => $csrf, 'email' => 'not-an-email', 'password' => 'Secret1234'];
        $response = $this->makeController()->login(new Request([], $post, ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $this->assertStringContainsString('Adresse mail non valide.', $response->getContent());
        // Régression PR #80 : login.php ne pré-remplit plus la valeur saisie en cas d'erreur
        $this->assertStringContainsString('name="email" value=""', $response->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testLoginRejectsUnknownEmailAndWrongPasswordWithGenericMessage(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234', verified: true);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $respUnknown = $this->makeController()->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'ghost@example.com',
            'password' => 'Secret1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $respWrongPwd = $this->makeController()->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'alice@example.com',
            'password' => 'WrongPass99',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $this->assertStringContainsString('Email ou mot de passe incorrect.', $respUnknown->getContent());
        $this->assertStringContainsString('Email ou mot de passe incorrect.', $respWrongPwd->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);
        $this->assertSame([], SessionSpy::$regenerated);
    }

    public function testLoginRejectsUnverifiedAccount(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'pending@example.com', 'pending', 'Secret1234', verified: false, verifyToken: 'tok123');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'pending@example.com',
            'password' => 'Secret1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $this->assertStringContainsString('Veuillez confirmer votre email avant de vous connecter.', $response->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);
        $this->assertSame([], SessionSpy::$regenerated);
    }

    public function testLoginRejectsInvitedAccountWithNullPasswordWithGenericError(): void
    {
        DatabaseTestHelper::insertUser(
            $this->pdo,
            'invited@etu.univ-amu.fr',
            null,
            null,
            verified: false,
            activationToken: hash('sha256', 'tok'),
            activationExpiresAt: '2099-01-01 00:00:00'
        );
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        foreach (['', 'Secret1234'] as $pwd) {
            $response = $this->makeController()->login(new Request([], [
                'csrf'     => $csrf,
                'email'    => 'invited@etu.univ-amu.fr',
                'password' => $pwd,
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

            $this->assertStringContainsString('Email ou mot de passe incorrect.', $response->getContent());
            $this->assertStringNotContainsString('Veuillez confirmer votre email', $response->getContent());
            $this->assertArrayNotHasKey('user', $_SESSION);
        }
    }

    public function testLoginSucceedsForVerifiedAccountTrimsEmailAndRegeneratesSession(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234', verified: true);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => '  alice@example.com  ',
            'password' => 'Secret1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Connexion réussie. Redirection...', $html);
        // Régression PR #80 : Meta::render() génère des attributs non quotés (attribut charset vide)
        $this->assertStringContainsString('<meta charset= http-equiv=refresh name= content=1;url=/>', $html);
        $this->assertStringNotContainsString('action="/login"', $html);
        $this->assertSame([true], SessionSpy::$regenerated);
        $this->assertSame(['id' => $id, 'email' => 'alice@example.com', 'role' => 1], $_SESSION['user']);
    }

    public function testLoginStoresTeacherAndAdminRolesInSession(): void
    {
        foreach ([2 => 'prof@example.com', 3 => 'admin@example.com'] as $role => $email) {
            DatabaseTestHelper::resetGlobals();
            $id = DatabaseTestHelper::insertUser($this->pdo, $email, "user_r{$role}", 'Secret1234', verified: true, role: $role);
            $csrf = Csrf::token();
            $_POST['csrf'] = $csrf;

            $response = $this->makeController()->login(new Request([], [
                'csrf'     => $csrf,
                'email'    => $email,
                'password' => 'Secret1234',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(['id' => $id, 'email' => $email, 'role' => $role], $_SESSION['user']);
        }
    }

    public function testRegisterFormAndRegisterRedirectToLoginWithoutSideEffects(): void
    {
        $rGet = $this->makeController('/register')->registerForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/register']));
        $this->assertSame(302, $rGet->getStatusCode());
        $this->assertSame('/login', $rGet->getHeaders()['Location'] ?? null);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $rPost = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'newuser@etu.univ-amu.fr',
            'login'        => 'new_user',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $this->assertSame(302, $rPost->getStatusCode());
        $this->assertSame('/login', $rPost->getHeaders()['Location'] ?? null);
        $this->assertNull($this->repo->findByEmail('newuser@etu.univ-amu.fr'));
        $this->assertSame([], MailSpy::$sent);

        // Même sans CSRF, POST /register redirige immédiatement vers /login
        $_POST = [];
        $rPostNoCsrf = $this->makeController('/register')->register(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));
        $this->assertSame(302, $rPostNoCsrf->getStatusCode());
        $this->assertSame('/login', $rPostNoCsrf->getHeaders()['Location'] ?? null);

        // Même connecté, GET /register redirige vers /login
        $_SESSION['user'] = ['id' => 1, 'email' => 'logged@univ-amu.fr'];
        $rLogged = $this->makeController('/register')->registerForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/register']));
        $this->assertSame(302, $rLogged->getStatusCode());
        $this->assertSame('/login', $rLogged->getHeaders()['Location'] ?? null);
    }

    public function testVerifyConfirmsAccountOnceAndRejectsEmptyOrUnknownTokens(): void
    {
        $token = str_repeat('ab', 32);
        $this->repo->create('verify@example.com', 'verify_me', 'Password123', $token);

        $respEmpty = $this->makeController('/verify')->verify(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify']));
        $this->assertStringContainsString('Lien invalide', $respEmpty->getContent());
        // Régression PR #80 : Layout n'émet plus <meta name="robots" content="noindex, nofollow">
        $this->assertStringNotContainsString('noindex, nofollow', $respEmpty->getContent());

        $respWrong = $this->makeController('/verify')->verify(new Request(['token' => 'nope'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify?token=nope']));
        $this->assertStringContainsString('Lien invalide', $respWrong->getContent());

        $respOk = $this->makeController('/verify')->verify(new Request(['token' => $token], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify?token=' . $token]));
        $this->assertSame(200, $respOk->getStatusCode());
        $this->assertStringContainsString('Email vérifié', $respOk->getContent());
        $this->assertTrue($this->repo->findByEmail('verify@example.com')?->verified);

        // Second use of the same token must fail
        $respReplay = $this->makeController('/verify')->verify(new Request(['token' => $token], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify?token=' . $token]));
        $this->assertStringContainsString('Lien invalide', $respReplay->getContent());
    }

    public function testLogoutClearsSessionDestroysItAndRedirectsHome(): void
    {
        $_SESSION['user'] = ['id' => 1, 'email' => 'alice@example.com'];
        $_SESSION['csrf'] = 'abc';

        $response = $this->makeController('/logout')->logout(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/logout']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/', $response->getHeaders()['Location'] ?? null);
        $this->assertSame([], $_SESSION);
        $this->assertSame(1, SessionSpy::$destroyed);
    }

    public function testLoginCombinesCsrfAndInvalidEmailErrorsTogether(): void
    {
        $_POST['csrf'] = 'bad';
        $response = $this->makeController('/login')->login(new Request([], [
            'csrf'     => 'bad',
            'email'    => 'not-valid',
            'password' => '',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        $html = $response->getContent();
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $html);
        $this->assertStringContainsString('Adresse mail non valide.', $html);
    }

    public function testActivateGetValidatesTokenAndTrimsWhitespace(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        $past = (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');

        $this->repo->createInvited('valid@etu.univ-amu.fr', 2, $tokenHash, $future);
        $expiredRaw = bin2hex(random_bytes(32));
        $this->repo->createInvited('expired@etu.univ-amu.fr', 1, hash('sha256', $expiredRaw), $past);
        $nullExpRaw = bin2hex(random_bytes(32));
        DatabaseTestHelper::insertUser($this->pdo, 'nullexp@etu.univ-amu.fr', null, null, verified: false, activationToken: hash('sha256', $nullExpRaw), activationExpiresAt: null);
        $verifiedRaw = bin2hex(random_bytes(32));
        DatabaseTestHelper::insertUser($this->pdo, 'ver@etu.univ-amu.fr', 'ver_u', 'Pass1234', verified: true, activationToken: hash('sha256', $verifiedRaw), activationExpiresAt: $future);

        // Jetons invalides, expirés, vides, ou empreinte SHA-256 directe
        foreach (['', '   ', 'unknown', $expiredRaw, $nullExpRaw, $verifiedRaw, $tokenHash] as $badToken) {
            $resp = $this->makeController('/activate')->activate(new Request(
                ['token' => $badToken],
                [],
                ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/activate']
            ));
            $this->assertSame(200, $resp->getStatusCode());
            $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $resp->getContent());
            $this->assertStringNotContainsString('action="/activate"', $resp->getContent());
        }

        // Jeton valide entouré d'espaces -> formulaire affiché avec email et CSRF
        $respOk = $this->makeController('/activate')->activate(new Request(
            ['token' => '  ' . $rawToken . '  '],
            [],
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/activate']
        ));
        $html = $respOk->getContent();
        $this->assertSame(200, $respOk->getStatusCode());
        $this->assertStringContainsString('<strong>valid@etu.univ-amu.fr</strong>', $html);
        $this->assertStringContainsString('action="/activate"', $html);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html);
        $this->assertStringContainsString('name="token" value="' . $rawToken . '"', $html);
    }

    public function testActivatePostValidatesCsrfTokenAndFormFields(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('act@etu.univ-amu.fr', 1, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        DatabaseTestHelper::insertUser($this->pdo, 'taken@univ-amu.fr', 'taken_u', 'Pass1234', verified: true);

        // 1. CSRF invalide avec jeton valide -> erreur CSRF, formulaire toujours affiché
        $_POST['csrf'] = 'wrong';
        $rCsrf = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => 'wrong',
            'token'        => $rawToken,
            'login'        => 'x',
            'password'     => '123',
            'confirmation' => '456',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rCsrf->getContent());
        $this->assertStringNotContainsString('Le pseudo doit contenir', $rCsrf->getContent());
        $this->assertStringContainsString('action="/activate"', $rCsrf->getContent());

        // 2. CSRF invalide ET jeton invalide -> activate.php entre dans else et masque l'erreur CSRF
        $rBothBad = $this->makeController('/activate')->activate(new Request([], [
            'csrf'  => 'wrong',
            'token' => 'nope',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rBothBad->getContent());
        $this->assertStringNotContainsString('Session expirée', $rBothBad->getContent());

        // 3. CSRF valide, jeton invalide -> court-circuit avant validation login/mot de passe
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $rBadTok = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => 'nope',
            'login'        => 'x',
            'password'     => '123',
            'confirmation' => '456',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rBadTok->getContent());
        $this->assertStringNotContainsString('Le pseudo doit contenir', $rBadTok->getContent());

        // 4. Pseudo invalide + mot de passe trop court (confirmation ignorée par elseif)
        $rShort = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => '  ab  ',
            'password'     => '1234567',
            'confirmation' => 'mismatch',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $htmlShort = $rShort->getContent();
        $this->assertStringContainsString('Le pseudo doit contenir entre 3 et 30 caractères', $htmlShort);
        $this->assertStringContainsString('Le mot de passe doit contenir au moins 8 caractères.', $htmlShort);
        $this->assertStringNotContainsString('ne correspondent pas', $htmlShort);
        $this->assertStringContainsString('name="login" value="ab"', $htmlShort);

        // 5. Pseudo de 31 caractères rejeté
        $rLong = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => str_repeat('a', 31),
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Le pseudo doit contenir entre 3 et 30 caractères', $rLong->getContent());

        // 6. Pseudo déjà utilisé + confirmation différente collectés ensemble
        $rDup = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => 'taken_u',
            'password'     => 'ValidPass123',
            'confirmation' => 'OtherPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $htmlDup = $rDup->getContent();
        $this->assertStringContainsString('Ce pseudo est déjà utilisé.', $htmlDup);
        $this->assertStringContainsString('Les mots de passe ne correspondent pas.', $htmlDup);
        $this->assertFalse($this->repo->findByEmail('act@etu.univ-amu.fr')?->verified);
    }

    public function testActivatePostSucceedsPreservesSpacesAndRoleBlocksReplayAndHandlesDbFailure(): void
    {
        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('ok@etu.univ-amu.fr', 2, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // Activation avec pseudo exact 30 caractères (avec espaces/retour ligne trimmés) et mot de passe de 8 octets avec espaces
        $login30 = str_repeat('z', 30);
        $pwd = '  ab12  ';
        $resp = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => "  {$login30}\n",
            'password'     => $pwd,
            'confirmation' => $pwd,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));

        $html = $resp->getContent();
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertStringContainsString('Votre compte est activé.', $html);
        $this->assertStringContainsString('href="/login"', $html);
        $this->assertStringNotContainsString('action="/activate"', $html);
        $this->assertArrayNotHasKey('user', $_SESSION);

        $user = $this->repo->findByEmail('ok@etu.univ-amu.fr');
        $this->assertNotNull($user);
        $this->assertTrue($user->verified);
        $this->assertSame($login30, $user->login);
        $this->assertSame(2, $user->role);
        $this->assertTrue($user->verifyPassword($pwd));
        $this->assertFalse($user->verifyPassword(trim($pwd)));
        $this->assertNull($user->activationExpiresAt);

        // Rejeu impossible
        $replay = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => 'abc',
            'password'     => 'OtherPass123',
            'confirmation' => 'OtherPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $replay->getContent());
        $this->assertSame($login30, $this->repo->findByEmail('ok@etu.univ-amu.fr')?->login);

        // Échec BDD lors de activateAccount() (ex. condition de course / trigger UPDATE) -> message générique "Lien d'activation invalide ou expiré."
        $rawToken2 = bin2hex(random_bytes(32));
        $this->repo->createInvited('race@etu.univ-amu.fr', 1, hash('sha256', $rawToken2), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        $this->pdo->exec("CREATE TRIGGER block_act_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'race'); END;");

        $rFail = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken2,
            'login'        => 'abc',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rFail->getContent());
        $this->assertFalse($this->repo->findByEmail('race@etu.univ-amu.fr')?->verified);
    }

    public function testActivatePostWhileLoggedInKeepsExistingSessionIntact(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_s', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('other@etu.univ-amu.fr', 1, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $resp = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => 'other_u',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));

        $this->assertStringContainsString('Votre compte est activé.', $resp->getContent());
        $this->assertSame(['id' => $adminId, 'email' => 'admin@univ-amu.fr'], $_SESSION['user']);
    }

    public function testActivateAuditEdgeCasesMinLoginBrokenPdoAndPostGetPriority(): void
    {
        // Jeton vide sur PDO cassé : findByActivationToken() n'est pas appelé
        $brokenCtrl = new AuthController(new UserRepository(DatabaseTestHelper::createBrokenPdo()), DatabaseTestHelper::createView(['currentPath' => '/activate']));
        $rBroken = $brokenCtrl->activate(new Request(['token' => '   '], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/activate']));
        $this->assertSame(200, $rBroken->getStatusCode());
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rBroken->getContent());

        // Pseudo invalide déjà présent en base : l'erreur de format prime sur l'erreur de doublon
        DatabaseTestHelper::insertUser($this->pdo, 'short@univ-amu.fr', 'a', 'Pass1234', verified: true);
        $rawToken = bin2hex(random_bytes(32));
        $this->repo->createInvited('min3@etu.univ-amu.fr', 1, hash('sha256', $rawToken), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rFmt = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken,
            'login'        => 'a',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Le pseudo doit contenir entre 3 et 30 caractères', $rFmt->getContent());
        $this->assertStringNotContainsString('déjà utilisé', $rFmt->getContent());

        // Priorité POST > GET : un token POST vide masque un token GET valide (Request::get utilise ??)
        $rEmptyPost = $this->makeController('/activate')->activate(new Request(
            get: ['token' => $rawToken],
            post: ['csrf' => $csrf, 'token' => '', 'login' => 'abc', 'password' => 'ValidPass123', 'confirmation' => 'ValidPass123'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate?token=' . $rawToken]
        ));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rEmptyPost->getContent());
        $this->assertFalse($this->repo->findByEmail('min3@etu.univ-amu.fr')?->verified);

        // Priorité POST > GET : un token POST valide prévaut sur un token GET invalide, et pseudo de 3 caractères accepté
        $rOk = $this->makeController('/activate')->activate(new Request(
            get: ['token' => 'wrong'],
            post: ['csrf' => $csrf, 'token' => $rawToken, 'login' => 'abc', 'password' => 'ValidPass123', 'confirmation' => 'ValidPass123'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate?token=wrong']
        ));
        $this->assertStringContainsString('Votre compte est activé.', $rOk->getContent());
        $this->assertSame('abc', $this->repo->findByEmail('min3@etu.univ-amu.fr')?->login);

        // Lorsque activateAccount() échoue (trigger), $pendingUser reste non-null donc le formulaire reste affiché avec l'erreur
        $rawToken2 = bin2hex(random_bytes(32));
        $this->repo->createInvited('keepform@etu.univ-amu.fr', 1, hash('sha256', $rawToken2), (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s'));
        $this->pdo->exec("CREATE TRIGGER block_act_keep BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");
        $rKeep = $this->makeController('/activate')->activate(new Request([], [
            'csrf'         => $csrf,
            'token'        => $rawToken2,
            'login'        => 'xyz',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/activate']));
        $this->assertStringContainsString('Lien d&#039;activation invalide ou expiré.', $rKeep->getContent());
        $this->assertStringContainsString('action="/activate"', $rKeep->getContent());
    }

    public function testLoginDoesNotTrimPasswordAndDoesNotRotateCsrfToken(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234', verified: true);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rSpaces = $this->makeController('/login')->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'alice@example.com',
            'password' => ' Secret1234 ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));
        $this->assertStringContainsString('Email ou mot de passe incorrect.', $rSpaces->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);

        $rOk = $this->makeController('/login')->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'alice@example.com',
            'password' => 'Secret1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));
        $this->assertStringContainsString('Connexion réussie.', $rOk->getContent());
        $this->assertSame($csrf, Csrf::token());
    }

    public function testVerifyRejectsEmptyTokenEvenWhenRowHasEmptyStringToken(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'emptyv@example.com', 'empty_v', 'Pass1234', verified: false, verifyToken: '');

        $resp = $this->makeController('/verify')->verify(new Request(['token' => ''], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify?token=']));
        $this->assertStringContainsString('Lien invalide', $resp->getContent());
        $this->assertFalse($this->repo->findById($id)?->verified);
    }

    public function testLoginDoesNotLowercaseEmailBeforeRepositoryLookup(): void
    {
        // Contrairement à AdminController::createUser(), AuthController::login() ne normalise pas en minuscules
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice_case', 'Secret1234', verified: true);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $resp = $this->makeController('/login')->login(new Request([], [
            'csrf'     => $csrf,
            'email'    => 'ALICE@EXAMPLE.COM',
            'password' => 'Secret1234',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login']));

        // Sous SQLite (comparaison binaire par défaut), l'email en majuscules ne correspond pas
        $this->assertStringContainsString('Email ou mot de passe incorrect.', $resp->getContent());
        $this->assertArrayNotHasKey('user', $_SESSION);
    }
}
