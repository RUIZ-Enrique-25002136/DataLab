<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\SessionSpy;

final class AccountControllerTest extends TestCase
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

    private function makeController(): AccountController
    {
        return new AccountController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/account']));
    }

    private function loginAs(int $id, string $email): void
    {
        $_SESSION['user'] = ['id' => $id, 'email' => $email];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actionProvider(): array
    {
        return [
            'show'           => ['show'],
            'updateLogin'    => ['updateLogin'],
            'updatePassword' => ['updatePassword'],
            'delete'         => ['delete'],
        ];
    }

    #[DataProvider('actionProvider')]
    public function testAllActionsRedirectGuestToLogin(string $action): void
    {
        $response = $this->makeController()->$action(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
    }

    #[DataProvider('actionProvider')]
    public function testAllActionsRedirectStaleSessionToLogin(string $action): void
    {
        $this->loginAs(99999, 'deleted@example.com');

        $response = $this->makeController()->$action(new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
    }

    /**
     * @return array<string, array{int, string, bool}>
     */
    public static function roleDisplayProvider(): array
    {
        return [
            'Élève (1)'      => [1, 'Élève', false],
            'Professeur (2)' => [2, 'Professeur', false],
            'Admin (3)'      => [3, 'Admin', true],
        ];
    }

    #[DataProvider('roleDisplayProvider')]
    public function testShowDisplaysRoleLabelAndAdminLinkOnlyForAdmins(int $role, string $expectedLabel, bool $shouldShowAdminLink): void
    {
        $id = DatabaseTestHelper::insertUser(
            $this->pdo,
            "role{$role}@example.com",
            "user_role_{$role}",
            'Secret1234',
            verified: true,
            role: $role,
            createdAt: '2026-03-21 09:15:00'
        );
        $this->loginAs($id, "role{$role}@example.com");

        $response = $this->makeController()->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']));
        $html = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        // Régression PR #80 : Layout n'émet plus <meta name="robots" content="noindex, nofollow">
        $this->assertStringNotContainsString('noindex, nofollow', $html);
        $this->assertStringContainsString("role{$role}@example.com", $html);
        $this->assertStringContainsString("user_role_{$role}", $html);
        $this->assertStringContainsString('21/03/2026', $html);
        $this->assertStringContainsString('<span class="account-info-value">' . $expectedLabel . '</span>', $html);

        if ($shouldShowAdminLink) {
            $this->assertStringContainsString('href="/adminRole"', $html);
            $this->assertStringContainsString('href="/admin/users/new"', $html);
        } else {
            $this->assertStringNotContainsString('href="/adminRole"', $html);
            $this->assertStringNotContainsString('href="/admin/users/new"', $html);
        }

        // All 3 forms must include CSRF hidden inputs
        $this->assertSame(3, substr_count($html, 'name="csrf" value="' . Csrf::token() . '"'));
    }

    public function testShowHandlesLegacyAccountWithNullLoginAndNullCreatedAt(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'legacy@example.com', null, 'Secret1234', verified: true, role: 1, createdAt: null);
        $this->loginAs($id, 'legacy@example.com');

        $html = $this->makeController()->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']))->getContent();

        $this->assertStringContainsString('<span class="account-info-value">aucun</span>', $html);
        $this->assertStringNotContainsString('Inscrit le', $html);
    }

    public function testInvitedAccountWithNullPasswordCannotChangePasswordOrDeleteAccount(): void
    {
        $id = DatabaseTestHelper::insertUser(
            $this->pdo,
            'invited@etu.univ-amu.fr',
            null,
            null,
            verified: false,
            role: 1,
            activationToken: hash('sha256', 'tok'),
            activationExpiresAt: '2099-01-01 00:00:00',
        );
        $this->loginAs($id, 'invited@etu.univ-amu.fr');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rPwd = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => '',
            'new_password'          => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Le mot de passe actuel est incorrect.', $rPwd->getContent());

        $rDel = $this->makeController()->delete(new Request([], [
            'csrf'     => $csrf,
            'password' => '',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
        $this->assertSame(200, $rDel->getStatusCode());
        $this->assertNotNull($this->repo->findById($id));
    }

    public function testUpdateLoginRejectsInvalidCsrfFormatAndDuplicateLogin(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234');
        DatabaseTestHelper::insertUser($this->pdo, 'bob@example.com', 'bob_taken', 'Secret1234');
        $this->loginAs($id, 'alice@example.com');

        // Invalid CSRF
        $_POST['csrf'] = 'wrong';
        $r1 = $this->makeController()->updateLogin(new Request([], ['csrf' => 'wrong', 'login' => 'alice_new'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $r1->getContent());

        // Valid CSRF, invalid login format
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $r2 = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => 'no'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Le login doit contenir entre 3 et 30 caractères', $r2->getContent());

        // Valid CSRF, login already taken by bob
        $r3 = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => 'bob_taken'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Ce login est déjà utilisé.', $r3->getContent());

        $this->assertSame('alice', $this->repo->findById($id)?->login);
    }

    public function testUpdateLoginAllowsKeepingSameLoginAndChangingToValidNewLogin(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234');
        $this->loginAs($id, 'alice@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // Re-submitting identical login must succeed
        $rSame = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => 'alice'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $rSame->getContent());

        // Changing to new trimmed login
        $rNew = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => '  alice_2026  '], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $rNew->getContent());
        $this->assertStringContainsString('alice_2026', $rNew->getContent());
        $this->assertSame('alice_2026', $this->repo->findById($id)?->login);
    }

    public function testUpdateLoginHandlesDatabaseUpdateFailure(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'Secret1234');
        $this->pdo->exec("CREATE TRIGGER block_login_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");
        $this->loginAs($id, 'alice@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => 'alice_new'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));

        $this->assertStringContainsString('Une erreur est survenue.', $response->getContent());
    }

    public function testUpdatePasswordValidatesAllErrorPathsAndPersistsValidChange(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'CurrentPass1');
        $this->loginAs($id, 'alice@example.com');

        // 1. Invalid CSRF
        $_POST['csrf'] = 'bad';
        $r1 = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => 'bad',
            'current_password'      => 'CurrentPass1',
            'new_password'          => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $r1->getContent());

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // 2. Wrong current password
        $r2 = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'WrongCurrent',
            'new_password'          => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Le mot de passe actuel est incorrect.', $r2->getContent());

        // 3. Too short (7 chars)
        $r3 = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'CurrentPass1',
            'new_password'          => '1234567',
            'password_confirmation' => '1234567',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Le nouveau mot de passe doit contenir au moins 8 caractères.', $r3->getContent());

        // 4. Confirmation mismatch
        $r4 = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'CurrentPass1',
            'new_password'          => 'NewPass123',
            'password_confirmation' => 'OtherPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Les nouveaux mots de passe ne correspondent pas.', $r4->getContent());

        // 5. Valid password change (exact 8 chars boundary)
        $r5 = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'CurrentPass1',
            'new_password'          => '12345678',
            'password_confirmation' => '12345678',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Votre mot de passe a été modifié.', $r5->getContent());

        $updated = $this->repo->findById($id);
        $this->assertNotNull($updated);
        $this->assertFalse($updated->verifyPassword('CurrentPass1'));
        $this->assertTrue($updated->verifyPassword('12345678'));
    }

    public function testUpdatePasswordHandlesDatabaseError(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'CurrentPass1');
        $this->pdo->exec("CREATE TRIGGER block_pwd_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");
        $this->loginAs($id, 'alice@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'CurrentPass1',
            'new_password'          => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));

        $this->assertStringContainsString('Une erreur est survenue.', $response->getContent());
    }

    public function testDeleteRequiresValidCsrfAndPasswordThenDeletesAndLogsOut(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'alice@example.com', 'alice', 'DeleteMe123');
        $this->loginAs($id, 'alice@example.com');

        // 1. Invalid CSRF
        $_POST['csrf'] = 'bad';
        $r1 = $this->makeController()->delete(new Request([], ['csrf' => 'bad', 'password' => 'DeleteMe123'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $r1->getContent());
        $this->assertNotNull($this->repo->findById($id));
        $this->assertSame(0, SessionSpy::$destroyed);

        // 2. Wrong password
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $r2 = $this->makeController()->delete(new Request([], ['csrf' => $csrf, 'password' => 'WrongPass'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
        $this->assertStringContainsString('Mot de passe incorrect, le compte n&#039;a pas été supprimé.', $r2->getContent());
        $this->assertNotNull($this->repo->findById($id));
        $this->assertSame(0, SessionSpy::$destroyed);

        // 3. Correct password -> deletes account, destroys session, redirects home
        $r3 = $this->makeController()->delete(new Request([], ['csrf' => $csrf, 'password' => 'DeleteMe123'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
        $this->assertSame(302, $r3->getStatusCode());
        $this->assertSame('/', $r3->getHeaders()['Location'] ?? null);
        $this->assertNull($this->repo->findById($id));
        $this->assertSame([], $_SESSION);
        $this->assertSame(1, SessionSpy::$destroyed);
    }

    public function testUpdateLoginWorksForLegacyNullLoginAndBoundaryLengths(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'legacy@example.com', null, 'Secret1234');
        $this->loginAs($id, 'legacy@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // 3 chars min boundary
        $r3 = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => 'abc'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $r3->getContent());
        $this->assertStringNotContainsString('Votre mot de passe a été modifié.', $r3->getContent());
        $this->assertSame('abc', $this->repo->findById($id)?->login);

        // 30 chars max boundary
        $maxLogin = str_repeat('x', 30);
        $r30 = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => $maxLogin], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Votre Pseudo a été modifié.', $r30->getContent());
        $this->assertSame($maxLogin, $this->repo->findById($id)?->login);

        // 31 chars rejected
        $r31 = $this->makeController()->updateLogin(new Request([], ['csrf' => $csrf, 'login' => str_repeat('x', 31)], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account']));
        $this->assertStringContainsString('Le login doit contenir entre 3 et 30 caractères', $r31->getContent());
        $this->assertSame($maxLogin, $this->repo->findById($id)?->login);
    }

    public function testUpdatePasswordOnlyShowsPasswordSuccessBannerNotLoginBanner(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'banner@example.com', 'banner_u', 'OldPass123');
        $this->loginAs($id, 'banner@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $html = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'OldPass123',
            'new_password'          => ' New Pass 9 ',
            'password_confirmation' => ' New Pass 9 ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']))->getContent();

        $this->assertStringContainsString('Votre mot de passe a été modifié.', $html);
        $this->assertStringNotContainsString('Votre Pseudo a été modifié.', $html);
        $this->assertTrue($this->repo->findById($id)?->verifyPassword(' New Pass 9 '));
    }

    public function testEmptySessionUserArrayRedirectsToLoginAndStringIdIsAccepted(): void
    {
        $_SESSION['user'] = [];
        $rEmpty = $this->makeController()->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']));
        $this->assertSame(302, $rEmpty->getStatusCode());
        $this->assertSame('/login', $rEmpty->getHeaders()['Location'] ?? null);

        $id = DatabaseTestHelper::insertUser($this->pdo, 'str@example.com', 'str_user', 'Secret1234');
        $_SESSION['user'] = ['id' => (string) $id, 'email' => 'str@example.com'];
        $rStr = $this->makeController()->show(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account']));
        $this->assertSame(200, $rStr->getStatusCode());
        $this->assertStringContainsString('str_user', $rStr->getContent());
    }

    public function testUpdatePasswordDoesNotRegenerateSessionIdAndShortCircuitsOnFirstError(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'sess@example.com', 'sess_u', 'CurrentPass1');
        $this->loginAs($id, 'sess@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rErr = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'Wrong',
            'new_password'          => '123',
            'password_confirmation' => '456',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $errHtml = $rErr->getContent();
        $this->assertStringContainsString('Le mot de passe actuel est incorrect.', $errHtml);
        $this->assertStringNotContainsString('au moins 8 caractères', $errHtml);

        $rOk = $this->makeController()->updatePassword(new Request([], [
            'csrf'                  => $csrf,
            'current_password'      => 'CurrentPass1',
            'new_password'          => 'BrandNewPass9',
            'password_confirmation' => 'BrandNewPass9',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/password']));
        $this->assertStringContainsString('Votre mot de passe a été modifié.', $rOk->getContent());
        $this->assertSame([], SessionSpy::$regenerated);
    }

    public function testDeletePropagatesPdoExceptionWithoutClearingSession(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'delerr@example.com', 'del_err', 'DeleteMe123');
        $this->pdo->exec("CREATE TRIGGER block_user_del BEFORE DELETE ON users BEGIN SELECT RAISE(ABORT, 'delete failed'); END;");
        $this->loginAs($id, 'delerr@example.com');
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        try {
            $this->makeController()->delete(new Request([], [
                'csrf'     => $csrf,
                'password' => 'DeleteMe123',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/account/delete']));
            $this->fail('PDOException attendue lors de l\'échec de suppression.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('delete failed', $e->getMessage());
        }

        $this->assertNotNull($this->repo->findById($id));
        $this->assertSame($id, $_SESSION['user']['id'] ?? null);
        $this->assertSame(0, SessionSpy::$destroyed);
    }
}
