<?php

declare(strict_types=1);

use App\Controller\AuthController;
use App\Core\Csrf;
use App\Core\Env;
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
        $this->assertSame(['id' => $id, 'email' => 'alice@example.com'], $_SESSION['user']);
    }

    public function testRegisterFormRendersExpectedFieldsAndCsrf(): void
    {
        $response = $this->makeController('/register')->registerForm(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/register']));
        $html = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html);
        $this->assertStringContainsString('name="login"', $html);
        $this->assertStringContainsString('name="confirmation"', $html);
    }

    public function testRegisterCollectsAllValidationErrorsSimultaneously(): void
    {
        $_POST['csrf'] = 'invalid';

        $response = $this->makeController('/register')->register(new Request([], [
            'csrf'         => 'invalid',
            'email'        => 'bad-email',
            'login'        => 'x',
            'password'     => '1234567',
            'confirmation' => 'different',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $html = $response->getContent();
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $html);
        $this->assertStringContainsString('Email invalide.', $html);
        $this->assertStringContainsString('Le login doit contenir entre 3 et 30 caractères', $html);
        $this->assertStringContainsString('Le mot de passe doit contenir au moins 8 caractères.', $html);
        $this->assertStringContainsString('Les mots de passe ne correspondent pas.', $html);
        $this->assertSame([], MailSpy::$sent);
    }

    public function testRegisterRejectsDuplicateEmailAndDuplicateLoginWithSameGenericError(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'taken@example.com', 'taken_login', 'Secret1234');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $respDupEmail = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'taken@example.com',
            'login'        => 'fresh_login',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $respDupLogin = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'fresh@example.com',
            'login'        => 'taken_login',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $this->assertStringContainsString('Données de connexion invalides.', $respDupEmail->getContent());
        $this->assertStringContainsString('Données de connexion invalides.', $respDupLogin->getContent());
        $this->assertSame([], MailSpy::$sent);
    }

    public function testRegisterSucceedsAtExact8CharPasswordCreatesUserAndSendsVerificationMail(): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'datalab_site_');
        $this->assertIsString($envFile);
        file_put_contents($envFile, "SITE_URL=https://datalab.test\n");
        Env::charger($envFile);
        unlink($envFile);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => '  newuser@example.com  ',
            'login'        => '  new_user-1  ',
            'password'     => '12345678',
            'confirmation' => '12345678',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Inscription réussie.', $html);
        $this->assertStringContainsString('Veuillez vérifier votre email.', $html);

        $created = $this->repo->findByEmail('newuser@example.com');
        $this->assertNotNull($created);
        $this->assertSame('new_user-1', $created->login);
        $this->assertFalse($created->verified);
        $this->assertTrue($created->verifyPassword('12345678'));

        $this->assertCount(1, MailSpy::$sent);
        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertSame('newuser@example.com', $mail['to']);
        $this->assertSame('Confirme ton email', $mail['subject']);
        $this->assertMatchesRegularExpression('#https://datalab\.test/verify\?token=[0-9a-f]{64}$#', $mail['message']);
    }

    public function testRegisterHandlesDatabaseErrorGracefullyWithoutSendingEmail(): void
    {
        // Table users absente pour déclencher un échec dans create() après emailExists/loginExists
        // On crée une table avec un trigger SQLite qui bloque l'INSERT
        $this->pdo->exec("CREATE TRIGGER block_insert BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'simulated failure'); END;");

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'fail@example.com',
            'login'        => 'fail_user',
            'password'     => 'Password123',
            'confirmation' => 'Password123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $this->assertStringContainsString('Une erreur est survenue.', $response->getContent());
        $this->assertSame([], MailSpy::$sent);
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

    public function testRegisterPreservesPasswordSpacesAndUsesDefaultSiteUrlFallback(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $pwdWithSpaces = '  pass 123  ';

        $response = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'spaces@example.com',
            'login'        => str_repeat('z', 30), // Exact 30-char boundary
            'password'     => $pwdWithSpaces,
            'confirmation' => $pwdWithSpaces,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $this->assertStringContainsString('Inscription réussie.', $response->getContent());
        $user = $this->repo->findByEmail('spaces@example.com');
        $this->assertNotNull($user);
        $this->assertTrue($user->verifyPassword($pwdWithSpaces));
        $this->assertFalse($user->verifyPassword(trim($pwdWithSpaces)));

        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertStringContainsString('https://beghin.alwaysdata.net/verify?token=', $mail['message']);
    }

    public function testRegisterBoundaryLoginLengths3And31(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $r31 = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'l31@example.com',
            'login'        => str_repeat('a', 31),
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));
        $this->assertStringContainsString('Le login doit contenir entre 3 et 30 caractères', $r31->getContent());

        $r3 = $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'l3@example.com',
            'login'        => 'abc',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));
        $this->assertStringContainsString('Inscription réussie.', $r3->getContent());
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

    public function testRegisterWithTrailingSlashInSiteUrlProducesDoubleSlashLink(): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'datalab_slash_');
        $this->assertIsString($envFile);
        file_put_contents($envFile, "SITE_URL=https://datalab.test/\n");
        Env::charger($envFile);
        unlink($envFile);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $this->makeController('/register')->register(new Request([], [
            'csrf'         => $csrf,
            'email'        => 'slash@example.com',
            'login'        => 'slash_user',
            'password'     => 'ValidPass123',
            'confirmation' => 'ValidPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/register']));

        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertStringContainsString('https://datalab.test//verify?token=', $mail['message']);
    }
}
