<?php

declare(strict_types=1);

use App\Controller\AdminController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;
use Tests\Support\MailSpy;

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

    private function makeController(string $currentPath = '/adminRole'): AdminController
    {
        return new AdminController($this->repo, DatabaseTestHelper::createView(['currentPath' => $currentPath]));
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

    public function testCreateUserAndResendRedirectUnauthenticatedAndStaleSessionsToLogin(): void
    {
        foreach ([null, [], 'scalar', ['id' => 99999, 'email' => 'ghost@univ-amu.fr']] as $sessionUser) {
            $_SESSION = $sessionUser === null ? [] : ['user' => $sessionUser];

            $rGet = $this->makeController('/admin/users/new')->createUser(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/users/new']));
            $rPost = $this->makeController('/admin/users/new')->createUser(new Request([], ['email' => 'a@etu.univ-amu.fr'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $rResend = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['user_id' => '1'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));

            foreach ([$rGet, $rPost, $rResend] as $resp) {
                $this->assertSame(302, $resp->getStatusCode());
                $this->assertSame('/login', $resp->getHeaders()['Location'] ?? null);
            }
        }
        $this->assertSame([], MailSpy::$sent);
    }

    #[DataProvider('nonAdminRolesProvider')]
    public function testNonAdminCannotAccessCreateUserOrResendInvitation(int $role): void
    {
        $actorId = DatabaseTestHelper::insertUser($this->pdo, 'actor@univ-amu.fr', 'actor', 'Pass1234', verified: true, role: $role);
        $oldHash = hash('sha256', 'orig');
        $invId = DatabaseTestHelper::insertUser($this->pdo, 'inv@etu.univ-amu.fr', null, null, verified: false, activationToken: $oldHash, activationExpiresAt: '2099-01-01 00:00:00');
        $_SESSION['user'] = ['id' => $actorId, 'email' => 'actor@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rGet = $this->makeController('/admin/users/new')->createUser(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/users/new']));
        $rPost = $this->makeController('/admin/users/new')->createUser(new Request([], ['csrf' => $csrf, 'email' => 'new@etu.univ-amu.fr', 'role' => '3'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $rResend = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => $csrf, 'user_id' => (string) $invId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));

        foreach ([$rGet, $rPost, $rResend] as $resp) {
            $this->assertSame(302, $resp->getStatusCode());
            $this->assertSame('/', $resp->getHeaders()['Location'] ?? null);
        }
        $this->assertNull($this->repo->findByEmail('new@etu.univ-amu.fr'));
        $this->assertNotNull($this->repo->findByActivationToken($oldHash));
        $this->assertSame([], MailSpy::$sent);
    }

    public function testCreateUserGetDisplaysDefaultsAndCustomAllowedDomains(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_u', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];

        $rDefault = $this->makeController('/admin/users/new')->createUser(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/users/new']));
        $html = $rDefault->getContent();
        $this->assertSame(200, $rDefault->getStatusCode());
        $this->assertStringContainsString('univ-amu.fr, etu.univ-amu.fr', $html);
        $this->assertStringContainsString('<option value="1" selected>Élève</option>', $html);
        $this->assertStringContainsString('Invitations en attente (0)', $html);
        $this->assertStringContainsString('Aucune invitation en attente.', $html);

        DatabaseTestHelper::loadEnv("ALLOWED_EMAIL_DOMAINS=\"  alpha.fr , , beta.edu  \"\n");
        $rCustom = $this->makeController('/admin/users/new')->createUser(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('alpha.fr, beta.edu', $rCustom->getContent());
    }

    public function testCreateUserPostShortCircuitsValidationAndRetainsValidSelections(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_u', 'Pass1234', verified: true, role: 3);
        DatabaseTestHelper::insertUser($this->pdo, 'exists@univ-amu.fr', 'ex_u', 'Pass1234', verified: true);
        DatabaseTestHelper::insertUser($this->pdo, 'pending@etu.univ-amu.fr', null, null, verified: false, activationToken: hash('sha256', 'p'), activationExpiresAt: '2099-01-01 00:00:00');
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];

        // 1. CSRF invalide court-circuite avant domaine et rôle, tout en conservant email/rôle valides saisis
        $_POST['csrf'] = 'bad';
        $rCsrf = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => 'bad',
            'email' => '  Bad@GMAIL.COM ',
            'role'  => '2',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rCsrf->getContent());
        $this->assertStringNotContainsString('Adresse email universitaire non autorisée.', $rCsrf->getContent());
        $this->assertStringContainsString('value="bad@gmail.com"', $rCsrf->getContent());
        $this->assertStringContainsString('<option value="2" selected>Professeur</option>', $rCsrf->getContent());

        // 2. Domaine non autorisé
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        foreach (['', 'not-email', 'a@gmail.com', 'a@sub.univ-amu.fr', 'a@eviluniv-amu.fr'] as $badEmail) {
            $rDom = $this->makeController('/admin/users/new')->createUser(new Request([], [
                'csrf'  => $csrf,
                'email' => $badEmail,
                'role'  => '99',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $this->assertStringContainsString('Adresse email universitaire non autorisée.', $rDom->getContent());
            $this->assertStringNotContainsString('Rôle invalide.', $rDom->getContent());
            // Rôle invalide retombe sur 1
            $this->assertStringContainsString('<option value="1" selected>Élève</option>', $rDom->getContent());
        }

        // 3. Rôle invalide (y compris tableau, zéro en tête, décimal)
        foreach (['0', '4', '-1', 'abc', '2.5', '02', ['2'], ''] as $badRole) {
            $rRole = $this->makeController('/admin/users/new')->createUser(new Request([], [
                'csrf'  => $csrf,
                'email' => 'ok@etu.univ-amu.fr',
                'role'  => $badRole,
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $this->assertStringContainsString('Rôle invalide.', $rRole->getContent());
            $this->assertStringContainsString('<option value="1" selected>Élève</option>', $rRole->getContent());
        }

        // 4. Email déjà existant (vérifié ou déjà invité)
        foreach (['exists@univ-amu.fr', 'PENDING@ETU.UNIV-AMU.FR'] as $dupEmail) {
            $rDup = $this->makeController('/admin/users/new')->createUser(new Request([], [
                'csrf'  => $csrf,
                'email' => $dupEmail,
                'role'  => '2',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $this->assertStringContainsString('Un compte existe déjà avec cette adresse email.', $rDup->getContent());
            $this->assertStringContainsString('<option value="2" selected>Professeur</option>', $rDup->getContent());
        }

        // 5. ALLOWED_EMAIL_DOMAINS vide désactive tous les domaines (pas de fallback)
        DatabaseTestHelper::loadEnv("ALLOWED_EMAIL_DOMAINS=\"\"\n");
        $rEmptyDom = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => 'ok@univ-amu.fr',
            'role'  => '1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('Adresse email universitaire non autorisée.', $rEmptyDom->getContent());

        $this->assertSame([], MailSpy::$sent);
    }

    public function testCreateUserPostSucceedsStoresHashedTokenTrimsSiteUrlAndResetsForm(): void
    {
        DatabaseTestHelper::loadEnv("SITE_URL=https://datalab.test///\nALLOWED_EMAIL_DOMAINS=univ-amu.fr,etu.univ-amu.fr\n");
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_u', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // Rôle par défaut (omis) -> 1, email trimmé/minuscule
        $r1 = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => '  Alice.Dupont@ETU.UNIV-AMU.FR  ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $html1 = $r1->getContent();
        $this->assertSame(200, $r1->getStatusCode());
        $this->assertStringContainsString('Invitation envoyée à alice.dupont@etu.univ-amu.fr.', $html1);
        $this->assertStringContainsString('name="email" value=""', $html1);
        $this->assertStringContainsString('Invitations en attente (1)', $html1);

        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertSame('alice.dupont@etu.univ-amu.fr', $mail['to']);
        $this->assertSame('Activation de votre compte DataLab', $mail['subject']);
        $this->assertSame(1, preg_match('#https://datalab\.test/activate\?token=([0-9a-f]{64})$#', $mail['message'], $m));
        $rawToken = $m[1];

        // Le jeton stocké en base est l'empreinte SHA-256, pas le jeton brut
        $row = $this->pdo->query("SELECT role, verified, login, password, activation_token, activation_expires_at FROM users WHERE email = 'alice.dupont@etu.univ-amu.fr'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(1, (int) $row['role']);
        $this->assertSame(0, (int) $row['verified']);
        $this->assertNull($row['login']);
        $this->assertNull($row['password']);
        $this->assertSame(hash('sha256', $rawToken), $row['activation_token']);
        $this->assertNotSame($rawToken, $row['activation_token']);
        $this->assertNotNull($this->repo->findByActivationToken(hash('sha256', $rawToken)));

        // Rôle avec espaces périphériques (' 3 ') + fallback SITE_URL par défaut
        DatabaseTestHelper::resetEnv();
        $r2 = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => 'prof@univ-amu.fr',
            'role'  => ' 3 ',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('Invitation envoyée à prof@univ-amu.fr.', $r2->getContent());
        $this->assertStringContainsString('<option value="1" selected>Élève</option>', $r2->getContent());
        $this->assertSame(3, $this->repo->findByEmail('prof@univ-amu.fr')?->role);
        $this->assertStringContainsString('https://beghin.alwaysdata.net/activate?token=', MailSpy::last()['message'] ?? '');

        // Échec BDD lors de createInvited()
        $this->pdo->exec("CREATE TRIGGER block_inv_ins BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");
        $countBefore = count(MailSpy::$sent);
        $rFail = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => 'fail@univ-amu.fr',
            'role'  => '1',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('Une erreur est survenue lors de la création du compte.', $rFail->getContent());
        $this->assertCount($countBefore, MailSpy::$sent);
    }

    public function testResendInvitationValidatesRefreshesAndHandlesFailures(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_r', 'Pass1234', verified: true, role: 3);
        $verifiedId = DatabaseTestHelper::insertUser($this->pdo, 'ver@univ-amu.fr', 'ver_r', 'Pass1234', verified: true);
        $oldHash = hash('sha256', 'old_raw');
        $invId = DatabaseTestHelper::insertUser($this->pdo, 'inv@etu.univ-amu.fr', null, null, verified: false, activationToken: $oldHash, activationExpiresAt: '2020-01-01 00:00:00');
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];

        // 1. CSRF invalide court-circuite avant user_id
        $_POST['csrf'] = 'bad';
        $rCsrf = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => 'bad', 'user_id' => 'abc'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rCsrf->getContent());
        $this->assertStringNotContainsString('Utilisateur invalide.', $rCsrf->getContent());

        // 2. user_id invalide
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;
        foreach ([null, '', '0', '-5', 'abc', '1.5', ['1']] as $badId) {
            $rBad = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => $csrf, 'user_id' => $badId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
            $this->assertStringContainsString('Utilisateur invalide.', $rBad->getContent());
        }

        // 3. Utilisateur inconnu ou déjà vérifié
        foreach (['99999', (string) $verifiedId] as $target) {
            $rNone = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => $csrf, 'user_id' => $target], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
            $this->assertStringContainsString('Aucune invitation en attente pour cet utilisateur.', $rNone->getContent());
        }
        $this->assertSame([], MailSpy::$sent);

        // 4. Succès sur invitation expirée : nouveau jeton valide, ancien invalidé
        $rOk = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => $csrf, 'user_id' => (string) $invId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertSame(200, $rOk->getStatusCode());
        $this->assertStringContainsString('Nouveau lien d&#039;activation envoyé à inv@etu.univ-amu.fr.', $rOk->getContent());
        $this->assertCount(1, MailSpy::$sent);
        $mail = MailSpy::last();
        $this->assertNotNull($mail);
        $this->assertSame(1, preg_match('#token=([0-9a-f]{64})$#', $mail['message'], $m));
        $newHash = hash('sha256', $m[1]);
        $this->assertNotSame($oldHash, $newHash);
        $this->assertNull($this->repo->findByActivationToken($oldHash));
        $this->assertSame($invId, $this->repo->findByActivationToken($newHash)?->id);

        // 5. Échec BDD lors de refreshActivationToken()
        $this->pdo->exec("CREATE TRIGGER block_res_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'fail'); END;");
        $rFail = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], ['csrf' => $csrf, 'user_id' => (string) $invId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Impossible de renvoyer l&#039;invitation.', $rFail->getContent());
        $this->assertCount(1, MailSpy::$sent);
    }

    public function testCreateUserAndResendAuditEdgeCases(): void
    {
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin_e', 'Pass1234', verified: true, role: 3);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr'];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        // ALLOWED_EMAIL_DOMAINS composé uniquement de virgules/espaces ou mot-clé INI null (non quoté -> "") -> []
        foreach (["ALLOWED_EMAIL_DOMAINS=\" , , \"\n", "ALLOWED_EMAIL_DOMAINS=null\n"] as $envStr) {
            DatabaseTestHelper::loadEnv($envStr);
            $r = $this->makeController('/admin/users/new')->createUser(new Request([], [
                'csrf'  => $csrf,
                'email' => 'u@univ-amu.fr',
                'role'  => '1',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $this->assertStringContainsString('Adresse email universitaire non autorisée.', $r->getContent());
        }

        // SITE_URL vide ou "/" produit un lien relatif /activate?token=...
        foreach (["SITE_URL=\"\"\n", "SITE_URL=/\n"] as $idx => $envStr) {
            DatabaseTestHelper::loadEnv($envStr . "ALLOWED_EMAIL_DOMAINS=univ-amu.fr\n");
            $this->makeController('/admin/users/new')->createUser(new Request([], [
                'csrf'  => $csrf,
                'email' => "rel{$idx}@univ-amu.fr",
                'role'  => '1',
            ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
            $this->assertMatchesRegularExpression('#\n/activate\?token=[0-9a-f]{64}$#', MailSpy::last()['message'] ?? '');
        }

        // role = '+2' accepté, '1e0' rejeté ; fenêtre d'expiration ~+7 jours
        DatabaseTestHelper::resetEnv();
        $rSci = $this->makeController('/admin/users/new')->createUser(new Request([], [
            'csrf'  => $csrf,
            'email' => 'sci@univ-amu.fr',
            'role'  => '1e0',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new']));
        $this->assertStringContainsString('Rôle invalide.', $rSci->getContent());

        $before = time();
        $this->makeController('/admin/users/new')->createUser(new Request(
            get: ['email' => 'plus@univ-amu.fr'],
            post: ['csrf' => $csrf, 'role' => '+2'],
            server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/new?email=plus@univ-amu.fr']
        ));
        $after = time();
        $created = $this->repo->findByEmail('plus@univ-amu.fr');
        $this->assertNotNull($created);
        $this->assertSame(2, $created->role);
        $this->assertNotNull($created->activationExpiresAt);
        $expTs = strtotime($created->activationExpiresAt);
        $this->assertIsInt($expTs);
        $this->assertGreaterThanOrEqual($before + 7 * 86400 - 5, $expTs);
        $this->assertLessThanOrEqual($after + 7 * 86400 + 5, $expTs);

        // resendInvitation : '01' rejeté (octal), ' +id ' / ' id ' accepté, et réinitialise email/selectedRole
        $rOct = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], [
            'csrf'    => $csrf,
            'user_id' => '0' . $created->id,
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Utilisateur invalide.', $rOct->getContent());

        $rTrim = $this->makeController('/admin/users/resend')->resendInvitation(new Request([], [
            'csrf'    => $csrf,
            'user_id' => ' +' . $created->id . ' ',
            'email'   => 'ignored@univ-amu.fr',
            'role'    => '3',
        ], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/users/resend']));
        $this->assertStringContainsString('Nouveau lien d&#039;activation envoyé à plus@univ-amu.fr.', $rTrim->getContent());
        $this->assertStringContainsString('name="email" value=""', $rTrim->getContent());
        $this->assertStringContainsString('<option value="1" selected>Élève</option>', $rTrim->getContent());
    }
}
