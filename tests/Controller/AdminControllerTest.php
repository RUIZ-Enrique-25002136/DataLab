<?php

declare(strict_types=1);

use App\Controller\AdminController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class AdminControllerTest extends TestCase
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

    private function makeController(): AdminController
    {
        return new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/adminRole']));
    }

    public function testRedirectsUnauthenticatedAndStaleSessionsToLogin(): void
    {
        $rGuest = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $this->assertSame(302, $rGuest->getStatusCode());
        $this->assertSame('/login', $rGuest->getHeaders()['Location'] ?? null);

        $_SESSION['user'] = ['id' => 99999, 'email' => 'deleted@example.com'];
        $rStale = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $this->assertSame(302, $rStale->getStatusCode());
        $this->assertSame('/login', $rStale->getHeaders()['Location'] ?? null);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function nonAdminRolesProvider(): array
    {
        return [
            'role 0 (invalid)'    => [0],
            'role 1 (Élève)'      => [1],
            'role 2 (Professeur)' => [2],
            'role 4 (invalid)'    => [4],
            'role -1 (invalid)'   => [-1],
        ];
    }

    #[DataProvider('nonAdminRolesProvider')]
    public function testNonAdminCannotAccessGetOrMutateViaPost(int $role): void
    {
        $actorId = DatabaseTestHelper::insertUser($this->pdo, 'actor@example.com', 'actor', 'Pass1234', verified: true, role: $role);
        $victimId = DatabaseTestHelper::insertUser($this->pdo, 'victim@example.com', 'victim', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $actorId, 'email' => 'actor@example.com'];

        $rGet = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $this->assertSame(302, $rGet->getStatusCode());
        $this->assertSame('/', $rGet->getHeaders()['Location'] ?? null);

        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        $rPost = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $victimId,
            'role'    => '3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertSame(302, $rPost->getStatusCode());
        $this->assertSame('/', $rPost->getHeaders()['Location'] ?? null);
        // Target role must remain untouched
        $this->assertSame(1, $this->repo->findById($victimId)?->role);
    }

    public function testAdminGetListsVerifiedMembersWithRoleSelectorsAndPagination(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin_boss', 'Pass1234', verified: true, role: 3);
        for ($i = 1; $i <= 11; $i++) {
            DatabaseTestHelper::insertUser($this->pdo, "m{$i}@example.com", "mem_{$i}", 'Pass1234', verified: true, role: ($i % 2) + 1);
        }
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];

        $r1 = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $html1 = $r1->getContent();

        $this->assertSame(200, $r1->getStatusCode());
        // Régression PR #80 : Layout n'émet plus <meta name="robots" content="noindex, nofollow">
        $this->assertStringNotContainsString('noindex, nofollow', $html1);
        $this->assertStringContainsString('Gestion des rôles', $html1);
        $this->assertStringContainsString('12 membres inscrits.', $html1);
        $this->assertStringContainsString('Page 1 sur 2', $html1);
        $this->assertStringContainsString('href="/adminRole?page=2"', $html1);
        $this->assertStringContainsString('name="csrf" value="' . Csrf::token() . '"', $html1);

        // Out-of-range page clamps cleanly
        $rClamp = $this->makeController()->adminRole(new Request(['page' => '50'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole?page=50']));
        $this->assertStringContainsString('Page 2 sur 2', $rClamp->getContent());
    }

    public function testAdminPostRejectsInvalidCsrf(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $targetId = DatabaseTestHelper::insertUser($this->pdo, 'stu@example.com', 'student', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $_POST['csrf'] = 'invalid';

        $response = $this->makeController()->adminRole(new Request([], [
            'csrf'    => 'invalid',
            'user_id' => (string) $targetId,
            'role'    => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $response->getContent());
        $this->assertSame(1, $this->repo->findById($targetId)?->role);
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function invalidRolePayloadProvider(): array
    {
        return [
            'user_id zero'     => ['0', '2'],
            'user_id negative' => ['-5', '2'],
            'user_id alpha'    => ['abc', '2'],
            'user_id null'     => [null, '2'],
            'role 0'           => ['2', '0'],
            'role 4'           => ['2', '4'],
            'role negative'    => ['2', '-1'],
            'role alpha'       => ['2', 'admin'],
            'role float'       => ['2', '2.5'],
            'role null'        => ['2', null],
        ];
    }

    #[DataProvider('invalidRolePayloadProvider')]
    public function testAdminPostRejectsInvalidUserIdOrRoleValues(mixed $userId, mixed $role): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $targetId = DatabaseTestHelper::insertUser($this->pdo, 'stu@example.com', 'student', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => $userId,
            'role'    => $role,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Données invalides.', $response->getContent());
        $this->assertSame(1, $this->repo->findById($targetId)?->role);
    }

    public function testAdminPostRejectsUnknownTargetUser(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => '99999',
            'role'    => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Utilisateur introuvable.', $response->getContent());
    }

    public function testAdminCannotDemoteOwnRoleButCanReaffirmRole3(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        foreach ([1, 2] as $lowerRole) {
            $resp = $this->makeController()->adminRole(new Request([], [
                'csrf'    => $csrf,
                'user_id' => (string) $adminId,
                'role'    => (string) $lowerRole,
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

            $this->assertStringContainsString('Vous ne pouvez pas retirer votre propre rôle administrateur.', $resp->getContent());
            $this->assertSame(3, $this->repo->findById($adminId)?->role);
        }

        // Keeping own role at 3 succeeds
        $respSame = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $adminId,
            'role'    => '3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Le rôle a été mis à jour.', $respSame->getContent());
        $this->assertSame(3, $this->repo->findById($adminId)?->role);
    }

    public function testAdminCanPromoteAndDemoteOtherUsersAcrossAllAllowedRoles(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $targetId = DatabaseTestHelper::insertUser($this->pdo, 'target@example.com', 'target_u', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        foreach ([2, 3, 1] as $newRole) {
            $response = $this->makeController()->adminRole(new Request([], [
                'csrf'    => $csrf,
                'user_id' => (string) $targetId,
                'role'    => (string) $newRole,
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString('Le rôle a été mis à jour.', $response->getContent());
            $this->assertSame($newRole, $this->repo->findById($targetId)?->role);
        }
    }

    public function testAdminPostHandlesDatabaseUpdateFailure(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $targetId = DatabaseTestHelper::insertUser($this->pdo, 'target@example.com', 'target_u', 'Pass1234', verified: true, role: 1);
        $this->pdo->exec("CREATE TRIGGER block_role_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");

        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $targetId,
            'role'    => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $this->assertStringContainsString('Une erreur est survenue.', $response->getContent());
        $this->assertSame(1, $this->repo->findById($targetId)?->role);
    }

    public function testAdminPostPreservesPaginationPageAndCanDemoteAnotherAdmin(): void
    {
        $admin1Id = DatabaseTestHelper::insertUser($this->pdo, 'admin1@example.com', 'admin_one', 'Pass1234', verified: true, role: 3);
        $admin2Id = DatabaseTestHelper::insertUser($this->pdo, 'admin2@example.com', 'admin_two', 'Pass1234', verified: true, role: 3);
        for ($i = 1; $i <= 10; $i++) {
            DatabaseTestHelper::insertUser($this->pdo, "m{$i}@example.com", "mem_{$i}", 'Pass1234', verified: true, role: 1);
        }

        $_SESSION['user'] = ['id' => $admin1Id, 'email' => 'admin1@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $response = $this->makeController()->adminRole(new Request(
            get: ['page' => '2'],
            post: ['csrf' => $csrf, 'user_id' => (string) $admin2Id, 'role' => '1'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole?page=2']
        ));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Le rôle a été mis à jour.', $html);
        $this->assertStringContainsString('Page 2 sur 2', $html);
        $this->assertStringContainsString('action="/adminRole?page=2"', $html);
        $this->assertSame(1, $this->repo->findById($admin2Id)?->role);
    }

    public function testAdminHandlesArrayInputsInvalidPageAndEmptySessionUser(): void
    {
        $_SESSION['user'] = [];
        $rEmpty = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $this->assertSame(302, $rEmpty->getStatusCode());
        $this->assertSame('/login', $rEmpty->getHeaders()['Location'] ?? null);

        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rArr = $this->makeController()->adminRole(new Request(
            get: ['page' => ['bad']],
            post: ['csrf' => $csrf, 'user_id' => ['1'], 'role' => ['2']],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']
        ));
        $this->assertSame(200, $rArr->getStatusCode());
        $this->assertStringContainsString('Données invalides.', $rArr->getContent());
    }

    public function testAdminPostChecksCsrfBeforeValidatingPayload(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $_POST['csrf'] = 'wrong';

        $response = $this->makeController()->adminRole(new Request([], [
            'csrf'    => 'wrong',
            'user_id' => 'invalid',
            'role'    => '999',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));

        $html = $response->getContent();
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $html);
        $this->assertStringNotContainsString('Données invalides.', $html);
    }

    public function testAdminRejectsLeadingZeroRoleAcceptsTrimmedIntAndHandlesNonArraySession(): void
    {
        $_SESSION['user'] = 'not-an-array';
        $rScalar = $this->makeController()->adminRole(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole']));
        $this->assertSame(302, $rScalar->getStatusCode());
        $this->assertSame('/login', $rScalar->getHeaders()['Location'] ?? null);

        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@example.com', 'admin', 'Pass1234', verified: true, role: 3);
        $targetId = DatabaseTestHelper::insertUser($this->pdo, 'target@example.com', 'target_u', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@example.com'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // filter_var('02', FILTER_VALIDATE_INT) renvoie false (format octal rejeté)
        $rOctal = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => (string) $targetId,
            'role'    => '02',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));
        $this->assertStringContainsString('Données invalides.', $rOctal->getContent());
        $this->assertSame(1, $this->repo->findById($targetId)?->role);

        // filter_var(' 2 ', FILTER_VALIDATE_INT) accepte les espaces périphériques
        $rTrim = $this->makeController()->adminRole(new Request([], [
            'csrf'    => $csrf,
            'user_id' => ' ' . $targetId . ' ',
            'role'    => ' 2 ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/adminRole']));
        $this->assertStringContainsString('Le rôle a été mis à jour.', $rTrim->getContent());
        $this->assertSame(2, $this->repo->findById($targetId)?->role);
    }
}
