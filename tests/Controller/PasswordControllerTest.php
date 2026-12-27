<?php

declare(strict_types=1);

use App\Controller\PasswordController;
use App\Core\Csrf;
use App\Core\Env;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\MailSpy;

final class PasswordControllerTest extends TestCase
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

    private function makeController(?UserRepository $repo = null, string $path = '/forgot-password'): PasswordController
    {
        return new PasswordController(
            $repo ?? $this->repo,
            DatabaseTestHelper::createView(['currentPath' => $path])
        );
    }

    public function testForgotGetDisplaysFormWithCsrfAndNoindex(): void
    {
        $response = $this->makeController()->forgot(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/forgot-password']));
        $html = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        // Régression PR #80 : Layout n'émet plus <meta name="robots" content="noindex, nofollow">
        $this->assertStringNotContainsString('noindex, nofollow', $html);
        $this->assertStringContainsString('action="/forgot-password"', $html);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html);
        $this->assertSame([], MailSpy::$sent);
    }

    public function testForgotPostRejectsInvalidCsrf(): void
    {
        Csrf::token();
        $_POST['csrf'] = 'bad';

        $response = $this->makeController()->forgot(new Request([], [
            'csrf'  => 'bad',
            'email' => 'alice@example.com',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));

        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $response->getContent());
        $this->assertSame([], MailSpy::$sent);
    }

    public function testForgotPostRejectsInvalidEmail(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->forgot(new Request([], [
            'csrf'  => $csrf,
            'email' => 'invalid-email',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));

        $this->assertStringContainsString('L&#039;email n&#039;est pas valide', $response->getContent());
        $this->assertSame([], MailSpy::$sent);
    }

    public function testForgotPostHidesNonExistentAccountWithoutSendingMail(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->forgot(new Request([], [
            'csrf'  => $csrf,
            'email' => 'nobody@example.com',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Si cet email existe, un lien vient d&#039;être envoyé', $html);
        $this->assertStringNotContainsString('action="/forgot-password"', $html);
        $this->assertSame([], MailSpy::$sent);
    }

    public function testForgotPostSetsResetTokenAndSendsMailForExistingUser(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123');
        $envFile = tempnam(sys_get_temp_dir(), 'datalab_pwd_');
        $this->assertIsString($envFile);
        file_put_contents($envFile, "SITE_URL=https://reset.test\n");
        Env::charger($envFile);
        unlink($envFile);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->forgot(new Request([], [
            'csrf'  => $csrf,
            'email' => '  alice@example.com  ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));

        $this->assertStringContainsString('Si cet email existe, un lien vient d&#039;être envoyé', $response->getContent());
        $this->assertCount(1, MailSpy::$sent);
        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertSame('alice@example.com', $mail['to']);
        $this->assertSame('Pour réinitialiser ton mot de passe', $mail['subject']);
        $this->assertMatchesRegularExpression('#https://reset\.test/reset-password\?token=([0-9a-f]{64})$#', $mail['message']);

        preg_match('#token=([0-9a-f]{64})#', $mail['message'], $matches);
        $this->assertTrue($this->repo->tokenExists($matches[1]));
    }

    public function testForgotPostCatchesPdoException(): void
    {
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController($brokenRepo)->forgot(new Request([], [
            'csrf'  => $csrf,
            'email' => 'alice@example.com',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));

        $this->assertStringContainsString('Une erreur s&#039;est produite', $response->getContent());
        $this->assertSame([], MailSpy::$sent);
    }

    public function testResetGetShowsInvalidLinkWhenTokenMissingOrUnknown(): void
    {
        $respEmpty = $this->makeController(null, '/reset-password')->reset(
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password'])
        );
        $this->assertStringContainsString('<p>Lien invalide</p>', $respEmpty->getContent());
        $this->assertStringNotContainsString('action="/reset-password"', $respEmpty->getContent());

        $respUnknown = $this->makeController(null, '/reset-password')->reset(
            new Request(['token' => 'unknown_token'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password?token=unknown_token'])
        );
        $this->assertStringContainsString('<p>Lien invalide</p>', $respUnknown->getContent());
        $this->assertStringNotContainsString('action="/reset-password"', $respUnknown->getContent());
    }

    public function testResetGetShowsFormForValidTokenWithHiddenCsrfAndToken(): void
    {
        $token = str_repeat('d4', 32);
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verifyToken: $token);

        $response = $this->makeController(null, '/reset-password')->reset(
            new Request(['token' => $token], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password?token=' . $token])
        );

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        // Régression PR #80 : Layout n'émet plus <meta name="robots" content="noindex, nofollow">
        $this->assertStringNotContainsString('noindex, nofollow', $html);
        $this->assertStringContainsString('action="/reset-password"', $html);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html);
        $this->assertStringContainsString('name="token" value="' . $token . '"', $html);
    }

    public function testResetPostValidatesCsrfLengthAndConfirmation(): void
    {
        $token = str_repeat('e5', 32);
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verifyToken: $token);
        $_POST['csrf'] = 'wrong';

        $response = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => 'wrong',
            'token'        => $token,
            'password'     => '1234567',
            'confirmation' => 'mismatch',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $html = $response->getContent();
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $html);
        $this->assertStringContainsString('Le mot de passe doit contenir au moins 8 caractères', $html);
        $this->assertStringContainsString('Les mots de passe ne correspondent pas', $html);
        // Token must remain intact because password was not reset
        $this->assertTrue($this->repo->tokenExists($token));
        $this->assertTrue($this->repo->findByEmail('alice@example.com')?->verifyPassword('OldPass123'));
    }

    public function testResetPostRejectsInvalidToken(): void
    {
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => 'nonexistent_token',
            'password'     => 'NewPass123',
            'confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $this->assertStringContainsString('Lien invalide', $response->getContent());
    }

    public function testResetPostUpdatesPasswordInvalidatesTokenAndBlocksReplay(): void
    {
        $token = str_repeat('f6', 32);
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verifyToken: $token);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => $token,
            'password'     => 'NewPass8',
            'confirmation' => 'NewPass8',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Mot de passe réinitialisé', $html);
        $this->assertStringContainsString('href="/login"', $html);
        $this->assertStringNotContainsString('action="/reset-password"', $html);

        $user = $this->repo->findByEmail('alice@example.com');
        $this->assertNotNull($user);
        $this->assertFalse($user->verifyPassword('OldPass123'));
        $this->assertTrue($user->verifyPassword('NewPass8'));
        $this->assertFalse($this->repo->tokenExists($token));

        // Replay must fail
        $replay = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => $token,
            'password'     => 'AnotherPass99',
            'confirmation' => 'AnotherPass99',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $this->assertStringContainsString('Lien invalide', $replay->getContent());
        $this->assertTrue($this->repo->findByEmail('alice@example.com')?->verifyPassword('NewPass8'));
    }

    public function testResetPostCatchesPdoException(): void
    {
        // Utilisation d'un trigger empêchant l'UPDATE tout en laissant tokenExists SELECT fonctionner
        $token = str_repeat('12', 32);
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verifyToken: $token);
        $this->pdo->exec("CREATE TRIGGER block_update BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'update error'); END;");

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => $token,
            'password'     => 'NewPass123',
            'confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $this->assertStringContainsString('Une erreur s&#039;est produite', $response->getContent());
    }

    public function testForgotUsesDefaultSiteUrlFallbackAndInvalidatesPreviousTokenOnReRequest(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $this->makeController()->forgot(new Request([], ['csrf' => $csrf, 'email' => 'alice@example.com'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
        $mail1 = MailSpy::last();
        $this->assertNotNull($mail1);
        $this->assertStringContainsString('https://beghin.alwaysdata.net/reset-password?token=', $mail1['message']);
        preg_match('#token=([0-9a-f]{64})#', $mail1['message'], $m1);

        $this->makeController()->forgot(new Request([], ['csrf' => $csrf, 'email' => 'alice@example.com'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
        $mail2 = MailSpy::last();
        $this->assertNotNull($mail2);
        preg_match('#token=([0-9a-f]{64})#', $mail2['message'], $m2);

        $this->assertNotSame($m1[1], $m2[1]);
        $this->assertFalse($this->repo->tokenExists($m1[1]));
        $this->assertTrue($this->repo->tokenExists($m2[1]));
    }

    public function testResetPostKeepsFormVisibleOnValidationErrorWithValidToken(): void
    {
        $token = str_repeat('78', 32);
        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verifyToken: $token);
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => $token,
            'password'     => '12345678',
            'confirmation' => 'different',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));

        $html = $response->getContent();
        $this->assertStringContainsString('Les mots de passe ne correspondent pas', $html);
        $this->assertStringNotContainsString('au moins 8 caractères', $html);
        // Form remains visible so user can retry
        $this->assertStringContainsString('action="/reset-password"', $html);
        $this->assertStringContainsString('name="token" value="' . $token . '"', $html);
    }

    public function testResetPostPropagatesPdoExceptionWhenTokenExistsFailsOutsideTryCatch(): void
    {
        // Documente le bug : PasswordController::reset() appelle tokenExists() ligne 99 hors du try/catch
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $this->expectException(PDOException::class);
        $this->makeController($brokenRepo, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => str_repeat('aa', 32),
            'password'     => 'NewPass123',
            'confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']));
    }

    public function testResetGuardsAgainstEmptyTokenStringAndSkipsTokenExistsQuery(): void
    {
        // Corrigé par PR #126 : PasswordController::reset() écarte désormais $token === ''
        $id = DatabaseTestHelper::insertUser($this->pdo, 'empty@example.com', 'empty_u', 'OldPass123', verifyToken: '');

        $getHtml = $this->makeController(null, '/reset-password')->reset(
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password'])
        )->getContent();
        $this->assertStringContainsString('<p>Lien invalide</p>', $getHtml);
        $this->assertStringNotContainsString('action="/reset-password"', $getHtml);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $postHtml = $this->makeController(null, '/reset-password')->reset(new Request([], [
            'csrf'         => $csrf,
            'token'        => '',
            'password'     => 'NewPass123',
            'confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/reset-password']))->getContent();
        $this->assertStringContainsString('Lien invalide', $postHtml);
        $this->assertStringNotContainsString('Mot de passe réinitialisé', $postHtml);
        $this->assertTrue($this->repo->findById($id)?->verifyPassword('OldPass123'));

        // Avec un jeton vide, tokenExists() n'est pas appelé même sur PDO cassé
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $brokenResp = $this->makeController($brokenRepo, '/reset-password')->reset(
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/reset-password'])
        );
        $this->assertSame(200, $brokenResp->getStatusCode());
        $this->assertStringContainsString('<p>Lien invalide</p>', $brokenResp->getContent());
    }

    public function testForgotShortCircuitsOnCsrfBeforeEmailValidationAndIgnoresMailFailure(): void
    {
        $_POST['csrf'] = 'wrong';
        $rCsrf = $this->makeController()->forgot(new Request([], [
            'csrf'  => 'wrong',
            'email' => 'not-an-email',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rCsrf->getContent());
        $this->assertStringNotContainsString('n&#039;est pas valide', $rCsrf->getContent());

        DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'OldPass123', verified: true, verifyToken: 'initial_tok');
        MailSpy::$returnValue = false;
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rMailFail = $this->makeController()->forgot(new Request([], [
            'csrf'  => $csrf,
            'email' => 'alice@example.com',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
        $this->assertStringContainsString('Si cet email existe', $rMailFail->getContent());
        $this->assertCount(1, MailSpy::$sent);
        // Le jeton d'un compte vérifié est bien écrasé même lorsque mail() renvoie false
        $this->assertFalse($this->repo->tokenExists('initial_tok'));
    }

    public function testForgotDoesNotSendMailOrOverwriteTokenForUnverifiedOrInvitedAccount(): void
    {
        // Corrigé par PR #126 : UserRepository::setToken() exige désormais verified = TRUE
        DatabaseTestHelper::insertUser($this->pdo, 'unv@example.com', 'unv', 'OldPass123', verified: false, verifyToken: 'keep_verify');
        $invHash = hash('sha256', 'keep_inv_raw');
        DatabaseTestHelper::insertUser(
            $this->pdo,
            'inv@etu.univ-amu.fr',
            null,
            null,
            verified: false,
            activationToken: $invHash,
            activationExpiresAt: '2099-01-01 00:00:00'
        );

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        foreach (['unv@example.com', 'inv@etu.univ-amu.fr'] as $email) {
            $resp = $this->makeController()->forgot(new Request([], [
                'csrf'  => $csrf,
                'email' => $email,
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/forgot-password']));
            $this->assertStringContainsString('Si cet email existe', $resp->getContent());
        }

        $this->assertSame([], MailSpy::$sent);
        $this->assertTrue($this->repo->tokenExists('keep_verify'));
        $this->assertNotNull($this->repo->findByActivationToken($invHash));
    }
}
