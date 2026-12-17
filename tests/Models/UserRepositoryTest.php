<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class UserRepositoryTest extends TestCase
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

    public function testCreateInsertsUnverifiedUserWithHashedPasswordAndToken(): void
    {
        $token = bin2hex(random_bytes(32));
        $created = $this->repo->create('alice@example.com', 'alice_01', 'StrongPass123!', $token);

        $this->assertTrue($created);

        $user = $this->repo->findByEmail('alice@example.com');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('alice@example.com', $user->email);
        $this->assertSame('alice_01', $user->login);
        $this->assertFalse($user->verified);
        $this->assertSame(1, $user->role);
        $this->assertNotSame('StrongPass123!', $user->passwordHash);
        $this->assertTrue($user->verifyPassword('StrongPass123!'));
        $this->assertTrue($this->repo->tokenExists($token));
    }

    public function testCreateRejectsDuplicateEmailAndDuplicateLogin(): void
    {
        $this->assertTrue($this->repo->create('dup@example.com', 'unique_login', 'Password123', 'tok1'));
        $this->assertFalse($this->repo->create('dup@example.com', 'other_login', 'Password123', 'tok2'));
        $this->assertFalse($this->repo->create('other@example.com', 'unique_login', 'Password123', 'tok3'));
    }

    public function testFindByEmailAndFindByIdReturnNullWhenNotFound(): void
    {
        $this->assertNull($this->repo->findByEmail('nobody@example.com'));
        $this->assertNull($this->repo->findById(0));
        $this->assertNull($this->repo->findById(-1));
        $this->assertNull($this->repo->findById(999999));
    }

    public function testFindByIdHydratesAllFieldsIncludingNullableLoginAndRole(): void
    {
        $id = DatabaseTestHelper::insertUser(
            $this->pdo,
            'legacy@example.com',
            null,
            'LegacyPass123',
            verified: true,
            role: 3,
            verifyToken: null,
            createdAt: '2025-12-31 23:59:59',
        );

        $user = $this->repo->findById($id);

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame($id, $user->id);
        $this->assertSame('legacy@example.com', $user->email);
        $this->assertNull($user->login);
        $this->assertTrue($user->verified);
        $this->assertSame(3, $user->role);
        $this->assertSame('2025-12-31 23:59:59', $user->createdAt);
    }

    public function testEmailExistsAndLoginExists(): void
    {
        $this->assertFalse($this->repo->emailExists('bob@example.com'));
        $this->assertFalse($this->repo->loginExists('bob_42'));

        $this->repo->create('bob@example.com', 'bob_42', 'Secret1234', 'tok_bob');

        $this->assertTrue($this->repo->emailExists('bob@example.com'));
        $this->assertTrue($this->repo->loginExists('bob_42'));
        $this->assertFalse($this->repo->emailExists('bob2@example.com'));
        $this->assertFalse($this->repo->loginExists('bob_43'));
    }

    public function testVerifyEmailMarksAccountVerifiedAndInvalidatesTokenOnce(): void
    {
        $token = str_repeat('a1', 32);
        $this->repo->create('carol@example.com', 'carol', 'Password123', $token);

        $this->assertFalse($this->repo->verifyEmail('wrong_token'));
        $this->assertFalse($this->repo->verifyEmail(''));
        $this->assertTrue($this->repo->verifyEmail($token));

        $user = $this->repo->findByEmail('carol@example.com');
        $this->assertNotNull($user);
        $this->assertTrue($user->verified);
        $this->assertFalse($this->repo->tokenExists($token));

        // Replaying the same verification token must fail
        $this->assertFalse($this->repo->verifyEmail($token));
    }

    public function testCountMembersAndFindPageFilterVerifiedAndOrderCorrectly(): void
    {
        $this->assertSame(0, $this->repo->countMembers());
        $this->assertSame([], $this->repo->findPage(10, 0));

        // Insert unverified accounts (must never be counted or listed)
        DatabaseTestHelper::insertUser($this->pdo, 'unv1@example.com', 'unv1', 'Pass1234', verified: false, createdAt: '2026-05-01 10:00:00');
        DatabaseTestHelper::insertUser($this->pdo, 'unv2@example.com', 'unv2', 'Pass1234', verified: false, createdAt: '2026-05-02 10:00:00');

        // Insert verified accounts including identical timestamps to test id DESC tie-breaker
        $id1 = DatabaseTestHelper::insertUser($this->pdo, 'm1@example.com', 'm1', 'Pass1234', verified: true, createdAt: '2026-01-01 10:00:00');
        $id2 = DatabaseTestHelper::insertUser($this->pdo, 'm2@example.com', 'm2', 'Pass1234', verified: true, createdAt: '2026-02-01 10:00:00');
        $id3 = DatabaseTestHelper::insertUser($this->pdo, 'm3@example.com', 'm3', 'Pass1234', verified: true, createdAt: '2026-02-01 10:00:00');
        $id4 = DatabaseTestHelper::insertUser($this->pdo, 'm4@example.com', 'm4', 'Pass1234', verified: true, createdAt: '2026-03-01 10:00:00');

        $this->assertSame(4, $this->repo->countMembers());

        $page1 = $this->repo->findPage(2, 0);
        $this->assertCount(2, $page1);
        $this->assertSame([$id4, $id3], [$page1[0]->id, $page1[1]->id]);

        $page2 = $this->repo->findPage(2, 2);
        $this->assertCount(2, $page2);
        $this->assertSame([$id2, $id1], [$page2[0]->id, $page2[1]->id]);

        // Boundary pagination: offset beyond total, limit 0
        $this->assertSame([], $this->repo->findPage(2, 10));
        $this->assertSame([], $this->repo->findPage(0, 0));
    }

    public function testUpdateLoginSucceedsAndRejectsDuplicateLogin(): void
    {
        $id1 = DatabaseTestHelper::insertUser($this->pdo, 'u1@example.com', 'login_one', 'Pass1234');
        DatabaseTestHelper::insertUser($this->pdo, 'u2@example.com', 'login_two', 'Pass1234');

        $this->assertTrue($this->repo->updateLogin($id1, 'login_renamed'));
        $this->assertSame('login_renamed', $this->repo->findById($id1)?->login);

        // Collision with u2's login triggers UNIQUE constraint caught by repository
        $this->assertFalse($this->repo->updateLogin($id1, 'login_two'));
        $this->assertSame('login_renamed', $this->repo->findById($id1)?->login);
    }

    public function testUpdateRolePersistsNewRoles(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'role@example.com', 'role_user', 'Pass1234', role: 1);

        $this->assertTrue($this->repo->updateRole($id, 2));
        $this->assertSame(2, $this->repo->findById($id)?->role);

        $this->assertTrue($this->repo->updateRole($id, 3));
        $this->assertSame(3, $this->repo->findById($id)?->role);

        $this->assertTrue($this->repo->updateRole($id, 1));
        $this->assertSame(1, $this->repo->findById($id)?->role);
    }

    public function testUpdatePasswordRehashesAndInvalidatesOldPassword(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'pwd@example.com', 'pwd_user', 'OldPassword1');

        $this->assertTrue($this->repo->updatePassword($id, 'NewPassword2!'));

        $updated = $this->repo->findById($id);
        $this->assertNotNull($updated);
        $this->assertFalse($updated->verifyPassword('OldPassword1'));
        $this->assertTrue($updated->verifyPassword('NewPassword2!'));
    }

    public function testDeleteRemovesAccountAndReturnsFalseWhenAbsent(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'del@example.com', 'del_user', 'Pass1234');

        $this->assertTrue($this->repo->delete($id));
        $this->assertNull($this->repo->findById($id));
        $this->assertFalse($this->repo->delete($id));
        $this->assertFalse($this->repo->delete(999999));
    }

    public function testPasswordResetTokenLifecycle(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'reset@example.com', 'reset_user', 'InitialPass1');

        $this->assertFalse($this->repo->setToken('missing@example.com', 'tok_missing'));

        $token1 = str_repeat('b2', 32);
        $token2 = str_repeat('c3', 32);

        $this->assertTrue($this->repo->setToken('reset@example.com', $token1));
        $this->assertTrue($this->repo->tokenExists($token1));

        // Overwriting token invalidates previous token
        $this->assertTrue($this->repo->setToken('reset@example.com', $token2));
        $this->assertFalse($this->repo->tokenExists($token1));
        $this->assertTrue($this->repo->tokenExists($token2));

        // Resetting password invalidates token and updates hash
        $this->assertFalse($this->repo->resetPassword($token1, 'ShouldFail123'));
        $this->assertTrue($this->repo->resetPassword($token2, 'BrandNewPass9'));
        $this->assertFalse($this->repo->tokenExists($token2));
        $this->assertFalse($this->repo->resetPassword($token2, 'ReplayFail123'));

        $user = $this->repo->findByEmail('reset@example.com');
        $this->assertNotNull($user);
        $this->assertFalse($user->verifyPassword('InitialPass1'));
        $this->assertTrue($user->verifyPassword('BrandNewPass9'));
    }

    public function testTokenExistsReturnsFalseOnNativeSqliteDueToSelectRowCount(): void
    {
        // Documente la non-portabilité PDO : PDOStatement::rowCount() renvoie 0 sur SELECT avec pdo_sqlite
        $rawSqlite = DatabaseTestHelper::createSqlitePdo(bufferedSelect: false);
        $rawRepo = new UserRepository($rawSqlite);
        $rawRepo->create('sqlite@example.com', 'sqlite_user', 'Password123', 'tok_sqlite');

        $this->assertTrue($rawRepo->emailExists('sqlite@example.com'));
        $this->assertFalse($rawRepo->tokenExists('tok_sqlite'));
    }

    public function testMethodsCatchPdoExceptionDuringExecute(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'ok@example.com', 'ok_user', 'Password123');
        $this->pdo->exec("CREATE TRIGGER block_ins BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'ins fail'); END;");
        $this->pdo->exec("CREATE TRIGGER block_upd BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, 'upd fail'); END;");

        $this->assertFalse($this->repo->create('a@b.com', 'alice', 'Password123', 'tok'));
        $this->assertFalse($this->repo->updateLogin($id, 'alice2'));
        $this->assertFalse($this->repo->updateRole($id, 2));
        $this->assertFalse($this->repo->updatePassword($id, 'NewPassword123'));
    }

    public function testPrepareOutsideTryCatchThrowsPdoExceptionWhenTableMissing(): void
    {
        // Documente le fait que prepare() est appelé hors du bloc try/catch dans UserRepository
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());

        foreach ([
            fn() => $brokenRepo->create('a@b.com', 'alice', 'Password123', 'tok'),
            fn() => $brokenRepo->updateLogin(1, 'alice'),
            fn() => $brokenRepo->updateRole(1, 2),
            fn() => $brokenRepo->updatePassword(1, 'Password123'),
        ] as $call) {
            $thrown = false;
            try {
                $call();
            } catch (PDOException) {
                $thrown = true;
            }
            $this->assertTrue($thrown);
        }
    }

    public function testUpdateMethodsReturnTrueEvenWhenTargetIdDoesNotExist(): void
    {
        // Documente l'incohérence avec delete()/setToken()/resetPassword()/verifyEmail() qui vérifient rowCount() > 0
        $this->assertTrue($this->repo->updateLogin(999999, 'ghost_login'));
        $this->assertTrue($this->repo->updateRole(999999, 2));
        $this->assertTrue($this->repo->updatePassword(999999, 'GhostPass123'));
    }

    public function testCountMembersTracksVerificationAndDeletionLifecycle(): void
    {
        $this->repo->create('life@example.com', 'life_user', 'Password123', 'life_tok');
        $this->assertSame(0, $this->repo->countMembers());

        $this->assertTrue($this->repo->verifyEmail('life_tok'));
        $this->assertSame(1, $this->repo->countMembers());

        $user = $this->repo->findByEmail('life@example.com');
        $this->assertNotNull($user);
        $this->assertTrue($this->repo->delete($user->id));
        $this->assertSame(0, $this->repo->countMembers());
    }

    public function testPreparedStatementsResistSqlInjectionPayloads(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'safe@example.com', 'safe_user', 'SafePass123', verified: true, verifyToken: 'valid_tok');

        $payloads = [
            "' OR '1'='1",
            "safe@example.com'; DROP TABLE users; --",
            "\" OR 1=1 --",
            "'; UPDATE users SET role=3 WHERE '1'='1",
        ];

        foreach ($payloads as $payload) {
            $this->assertNull($this->repo->findByEmail($payload));
            $this->assertFalse($this->repo->emailExists($payload));
            $this->assertFalse($this->repo->loginExists($payload));
            $this->assertFalse($this->repo->setToken($payload, 'hacked'));
            $this->assertFalse($this->repo->tokenExists($payload));
            $this->assertFalse($this->repo->resetPassword($payload, 'HackedPass123'));
            $this->assertFalse($this->repo->verifyEmail($payload));
        }

        // Verify table and original user remain completely intact
        $user = $this->repo->findById($id);
        $this->assertNotNull($user);
        $this->assertSame(1, $user->role);
        $this->assertSame('safe@example.com', $user->email);
        $this->assertTrue($user->verifyPassword('SafePass123'));
        $this->assertSame(1, $this->repo->countMembers());
    }

    public function testLoginExistsReturnsFalseForEmptyStringWhenOnlyNullLoginsExist(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'legacy@example.com', null, 'Pass1234', verified: true);

        $this->assertFalse($this->repo->loginExists(''));
    }

    public function testResetPasswordAndVerifyEmailDoNotGuardAgainstEmptyTokenString(): void
    {
        // Documente l'absence de garde `$token !== ''` dans UserRepository::resetPassword() et verifyEmail()
        $id = DatabaseTestHelper::insertUser($this->pdo, 'empty@example.com', 'empty_tok', 'OldPass123', verified: false, verifyToken: '');

        $this->assertTrue($this->repo->resetPassword('', 'NewPass123'));
        $user = $this->repo->findById($id);
        $this->assertNotNull($user);
        $this->assertTrue($user->verifyPassword('NewPass123'));

        $this->pdo->exec("UPDATE users SET verify_token = '' WHERE id = {$id}");
        $this->assertTrue($this->repo->verifyEmail(''));
        $this->assertTrue($this->repo->findById($id)?->verified);
    }

    public function testPaginateMembersOnEmptyAndPopulatedTableWithClamping(): void
    {
        // Table vide
        $empty = $this->repo->paginateMembers(1);
        $this->assertSame([], $empty['members']);
        $this->assertSame(1, $empty['page']);
        $this->assertSame(1, $empty['pages']);
        $this->assertSame(0, $empty['total']);

        // Pages hors bornes sur table vide
        $this->assertSame(1, $this->repo->paginateMembers(0)['page']);
        $this->assertSame(1, $this->repo->paginateMembers(-5)['page']);
        $this->assertSame(1, $this->repo->paginateMembers(99)['page']);

        // 5 membres vérifiés + 2 non vérifiés
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[$i] = DatabaseTestHelper::insertUser(
                $this->pdo,
                "p{$i}@example.com",
                "pag_{$i}",
                'Pass1234',
                verified: true,
                createdAt: "2026-01-0{$i} 10:00:00"
            );
        }
        DatabaseTestHelper::insertUser($this->pdo, 'unv1@example.com', 'unv_p1', 'Pass1234', verified: false);
        DatabaseTestHelper::insertUser($this->pdo, 'unv2@example.com', 'unv_p2', 'Pass1234', verified: false);

        // perPage = 2 -> 3 pages (2, 2, 1)
        $p1 = $this->repo->paginateMembers(1, 2);
        $this->assertSame(1, $p1['page']);
        $this->assertSame(3, $p1['pages']);
        $this->assertSame(5, $p1['total']);
        $this->assertSame([$ids[5], $ids[4]], array_map(fn(User $u) => $u->id, $p1['members']));

        $p3 = $this->repo->paginateMembers(3, 2);
        $this->assertSame(3, $p3['page']);
        $this->assertSame([$ids[1]], array_map(fn(User $u) => $u->id, $p3['members']));

        // Clamping page <= 0 et page > pages
        $this->assertSame(1, $this->repo->paginateMembers(0, 2)['page']);
        $this->assertSame(1, $this->repo->paginateMembers(-10, 2)['page']);
        $clampedHigh = $this->repo->paginateMembers(100, 2);
        $this->assertSame(3, $clampedHigh['page']);
        $this->assertCount(1, $clampedHigh['members']);

        // Multiple exact : 5 membres, perPage = 5 -> 1 page
        $exact = $this->repo->paginateMembers(1, 5);
        $this->assertSame(1, $exact['pages']);
        $this->assertCount(5, $exact['members']);

        // perPage par défaut (10)
        $default = $this->repo->paginateMembers(1);
        $this->assertSame(1, $default['pages']);
        $this->assertCount(5, $default['members']);
    }

    public function testPaginateMembersThrowsDivisionByZeroWhenPerPageIsZero(): void
    {
        // Documente l'absence de garde sur $perPage <= 0 dans UserRepository::paginateMembers()
        $this->expectException(DivisionByZeroError::class);
        $this->repo->paginateMembers(1, 0);
    }

    public function testPaginateMembersWithPerPageOneAndNegativePerPageOnSqlite(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'a@example.com', 'aaa', 'Pass1234', verified: true, createdAt: '2026-01-01 10:00:00');
        DatabaseTestHelper::insertUser($this->pdo, 'b@example.com', 'bbb', 'Pass1234', verified: true, createdAt: '2026-01-02 10:00:00');

        $onePerPage = $this->repo->paginateMembers(2, 1);
        $this->assertSame(2, $onePerPage['page']);
        $this->assertSame(2, $onePerPage['pages']);
        $this->assertSame(2, $onePerPage['total']);
        $this->assertCount(1, $onePerPage['members']);
        $this->assertSame('aaa', $onePerPage['members'][0]->login);

        // Sous SQLite, LIMIT négatif renvoie toutes les lignes (absence de garde $perPage < 1)
        $neg = $this->repo->paginateMembers(1, -2);
        $this->assertSame(1, $neg['pages']);
        $this->assertCount(2, $neg['members']);
    }
}
