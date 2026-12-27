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
            $this->assertNull($this->repo->findByActivationToken($payload));
            $this->assertFalse($this->repo->activateAccount($payload, 'hacked_login', 'HackedPass123'));
            $this->assertFalse($this->repo->refreshActivationToken(999999, $payload, '2099-01-01 00:00:00'));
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

    public function testSetTokenRejectsUnverifiedAndInvitedAccounts(): void
    {
        $this->repo->create('unv@example.com', 'unv_u', 'Pass1234', 'orig_tok');
        $invHash = hash('sha256', 'inv_raw');
        $this->repo->createInvited('inv@etu.univ-amu.fr', 1, $invHash, '2099-01-01 00:00:00');

        $this->assertFalse($this->repo->setToken('unv@example.com', 'new_tok'));
        $this->assertFalse($this->repo->setToken('inv@etu.univ-amu.fr', 'new_tok2'));
        $this->assertTrue($this->repo->tokenExists('orig_tok'));
        $this->assertNotNull($this->repo->findByActivationToken($invHash));
    }

    public function testCreateInvitedAndFindByActivationTokenLifecycle(): void
    {
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        $past = (new DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s');
        $hash = hash('sha256', 'raw_token_1');

        $this->assertTrue($this->repo->createInvited('student@etu.univ-amu.fr', User::ROLE_TEACHER, $hash, $future));
        // Email dupliqué rejeté
        $this->assertFalse($this->repo->createInvited('student@etu.univ-amu.fr', User::ROLE_STUDENT, hash('sha256', 'other'), $future));

        // Le compte invité n'est pas compté parmi les membres vérifiés
        $this->assertSame(0, $this->repo->countMembers());

        $found = $this->repo->findByActivationToken($hash);
        $this->assertInstanceOf(User::class, $found);
        $this->assertSame('student@etu.univ-amu.fr', $found->email);
        $this->assertNull($found->login);
        $this->assertNull($found->passwordHash);
        $this->assertFalse($found->verified);
        $this->assertSame(User::ROLE_TEACHER, $found->role);
        $this->assertSame($future, $found->activationExpiresAt);

        // Jetons vides, inconnus ou expirés rejetés
        $this->assertNull($this->repo->findByActivationToken(''));
        $this->assertNull($this->repo->findByActivationToken('raw_token_1'));
        $this->assertNull($this->repo->findByActivationToken('unknown'));

        $expiredHash = hash('sha256', 'expired_tok');
        $this->repo->createInvited('expired@etu.univ-amu.fr', 1, $expiredHash, $past);
        $this->assertNull($this->repo->findByActivationToken($expiredHash));

        // Date d'expiration NULL rejetée
        $nullExpHash = hash('sha256', 'null_exp');
        DatabaseTestHelper::insertUser($this->pdo, 'nullexp@etu.univ-amu.fr', null, null, verified: false, activationToken: $nullExpHash, activationExpiresAt: null);
        $this->assertNull($this->repo->findByActivationToken($nullExpHash));

        // Compte déjà vérifié avec activation_token rejeté
        $verifiedHash = hash('sha256', 'ver_tok');
        DatabaseTestHelper::insertUser($this->pdo, 'ver@etu.univ-amu.fr', 'ver_u', 'Pass1234', verified: true, activationToken: $verifiedHash, activationExpiresAt: $future);
        $this->assertNull($this->repo->findByActivationToken($verifiedHash));

        // Chaîne vide en base ignorée grâce à la garde $tokenHash === ''
        DatabaseTestHelper::insertUser($this->pdo, 'emptyact@etu.univ-amu.fr', null, null, verified: false, activationToken: '', activationExpiresAt: $future);
        $this->assertNull($this->repo->findByActivationToken(''));
    }

    public function testActivateAccountSetsCredentialsClearsTokenAndHandlesFailures(): void
    {
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        $past = (new DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s');
        DatabaseTestHelper::insertUser($this->pdo, 'taken@univ-amu.fr', 'taken_login', 'Pass1234', verified: true);

        $this->assertFalse($this->repo->activateAccount('', 'any_login', 'Password123'));
        $this->assertFalse($this->repo->activateAccount('nonexistent', 'any_login', 'Password123'));

        $expiredHash = hash('sha256', 'exp');
        $this->repo->createInvited('exp@etu.univ-amu.fr', 1, $expiredHash, $past);
        $this->assertFalse($this->repo->activateAccount($expiredHash, 'exp_login', 'Password123'));

        $hash = hash('sha256', 'valid_act');
        $this->repo->createInvited('ok@etu.univ-amu.fr', User::ROLE_ADMIN, $hash, $future);

        // Collision UNIQUE sur login -> renvoie false et laisse le compte non activé
        $this->assertFalse($this->repo->activateAccount($hash, 'taken_login', 'Password123'));
        $this->assertFalse($this->repo->findByEmail('ok@etu.univ-amu.fr')?->verified);

        // Activation nominale
        $this->assertTrue($this->repo->activateAccount($hash, 'fresh_admin', 'StrongPass99!'));
        $user = $this->repo->findByEmail('ok@etu.univ-amu.fr');
        $this->assertNotNull($user);
        $this->assertTrue($user->verified);
        $this->assertSame('fresh_admin', $user->login);
        $this->assertSame(User::ROLE_ADMIN, $user->role);
        $this->assertNull($user->activationExpiresAt);
        $this->assertTrue($user->verifyPassword('StrongPass99!'));
        $this->assertNull($this->repo->findByActivationToken($hash));

        $rawRow = $this->pdo->query("SELECT activation_token, activation_expires_at FROM users WHERE email = 'ok@etu.univ-amu.fr'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($rawRow);
        $this->assertNull($rawRow['activation_token']);
        $this->assertNull($rawRow['activation_expires_at']);

        // Rejeu impossible
        $this->assertFalse($this->repo->activateAccount($hash, 'other_login', 'OtherPass99!'));
    }

    public function testFindPendingInvitationsFiltersAndOrdersAndIncludesExpired(): void
    {
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        $past = (new DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s');

        // Exclus : vérifié, non vérifié hérité sans activation_token
        DatabaseTestHelper::insertUser($this->pdo, 'v@univ-amu.fr', 'ver', 'Pass1234', verified: true);
        DatabaseTestHelper::insertUser($this->pdo, 'legacy_unv@univ-amu.fr', 'leg', 'Pass1234', verified: false, verifyToken: 'vt');
        DatabaseTestHelper::insertUser($this->pdo, 'v_with_tok@univ-amu.fr', 'vt_u', 'Pass1234', verified: true, activationToken: 'h0', activationExpiresAt: $future);

        // Inclus : non vérifié avec activation_token (y compris expiré)
        $idOld = DatabaseTestHelper::insertUser($this->pdo, 'old@etu.univ-amu.fr', null, null, verified: false, createdAt: '2026-01-01 10:00:00', activationToken: 'h1', activationExpiresAt: $past);
        $idTie1 = DatabaseTestHelper::insertUser($this->pdo, 'tie1@etu.univ-amu.fr', null, null, verified: false, createdAt: '2026-02-01 10:00:00', activationToken: 'h2', activationExpiresAt: $future);
        $idTie2 = DatabaseTestHelper::insertUser($this->pdo, 'tie2@etu.univ-amu.fr', null, null, verified: false, createdAt: '2026-02-01 10:00:00', activationToken: 'h3', activationExpiresAt: $future);

        $pending = $this->repo->findPendingInvitations();
        $this->assertSame([$idTie2, $idTie1, $idOld], array_map(fn(User $u) => $u->id, $pending));
    }

    public function testRefreshActivationTokenAndBrokenPdoHandling(): void
    {
        $oldHash = hash('sha256', 'old');
        $newHash = hash('sha256', 'new');
        $past = (new DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');

        $invId = DatabaseTestHelper::insertUser($this->pdo, 'inv@etu.univ-amu.fr', null, null, verified: false, activationToken: $oldHash, activationExpiresAt: $past);
        $verId = DatabaseTestHelper::insertUser($this->pdo, 'ver@univ-amu.fr', 'ver_u', 'Pass1234', verified: true);
        $legacyId = DatabaseTestHelper::insertUser($this->pdo, 'leg@univ-amu.fr', 'leg_u', 'Pass1234', verified: false, verifyToken: 'vt');

        $this->assertTrue($this->repo->refreshActivationToken($invId, $newHash, $future));
        $this->assertNull($this->repo->findByActivationToken($oldHash));
        $this->assertSame($invId, $this->repo->findByActivationToken($newHash)?->id);

        // Compte vérifié ou inexistant -> false
        $this->assertFalse($this->repo->refreshActivationToken($verId, hash('sha256', 'x'), $future));
        $this->assertFalse($this->repo->refreshActivationToken(999999, hash('sha256', 'x'), $future));

        // Documente le comportement actuel : refreshActivationToken accepte aussi un compte hérité non vérifié sans activation_token
        $legHash = hash('sha256', 'leg_new');
        $this->assertTrue($this->repo->refreshActivationToken($legacyId, $legHash, $future));
        $this->assertSame($legacyId, $this->repo->findByActivationToken($legHash)?->id);

        // Contrairement à create()/update*, les nouvelles méthodes d'écriture encadrent prepare() dans try/catch
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $this->assertFalse($brokenRepo->createInvited('x@univ-amu.fr', 1, $newHash, $future));
        $this->assertFalse($brokenRepo->activateAccount($newHash, 'login', 'Password123'));
        $this->assertFalse($brokenRepo->refreshActivationToken(1, $newHash, $future));

        // En revanche findByActivationToken() propage PDOException
        $this->expectException(PDOException::class);
        $brokenRepo->findByActivationToken($newHash);
    }

    public function testActivationTokenExactBoundaryEmptyTokenGuardAndBrokenPendingQuery(): void
    {
        // Borne exacte : activation_expires_at === now (comparaison stricte >) est rejetée
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $eqHash = hash('sha256', 'exact_now');
        $this->repo->createInvited('now@etu.univ-amu.fr', 1, $eqHash, $now);
        $this->assertNull($this->repo->findByActivationToken($eqHash));
        $this->assertFalse($this->repo->activateAccount($eqHash, 'now_login', 'Password123'));

        // activateAccount('') renvoie false même si une ligne en base possède activation_token = ''
        $future = (new DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
        DatabaseTestHelper::insertUser($this->pdo, 'emptyact2@etu.univ-amu.fr', null, null, verified: false, activationToken: '', activationExpiresAt: $future);
        $this->assertFalse($this->repo->activateAccount('', 'empty_login', 'Password123'));

        // hydrate() distingue password = '' de password = NULL
        $this->pdo->exec("UPDATE users SET password = '' WHERE email = 'emptyact2@etu.univ-amu.fr'");
        $hydrated = $this->repo->findByEmail('emptyact2@etu.univ-amu.fr');
        $this->assertNotNull($hydrated);
        $this->assertSame('', $hydrated->passwordHash);
        $this->assertFalse($hydrated->verifyPassword(''));

        // Avec jeton vide, findByActivationToken() et activateAccount() ne touchent pas PDO
        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $this->assertNull($brokenRepo->findByActivationToken(''));
        $this->assertFalse($brokenRepo->activateAccount('', 'any', 'Password123'));

        // findPendingInvitations() propage PDOException (pas de try/catch)
        $this->expectException(PDOException::class);
        $brokenRepo->findPendingInvitations();
    }

    public function testFindAllStudentsFiltersVerifiedStudentsAndSortsByLoginThenEmail(): void
    {
        $this->assertSame([], $this->repo->findAllStudents());

        $sZoe = DatabaseTestHelper::insertUser($this->pdo, 'zoe@etu.univ-amu.fr', 'zoe', 'Pass1234', verified: true, role: User::ROLE_STUDENT);
        $sAlice = DatabaseTestHelper::insertUser($this->pdo, 'alice@etu.univ-amu.fr', 'alice', 'Pass1234', verified: true, role: User::ROLE_STUDENT);
        $sNullA = DatabaseTestHelper::insertUser($this->pdo, 'a.null@etu.univ-amu.fr', null, 'Pass1234', verified: true, role: User::ROLE_STUDENT);
        $sNullB = DatabaseTestHelper::insertUser($this->pdo, 'b.null@etu.univ-amu.fr', null, 'Pass1234', verified: true, role: User::ROLE_STUDENT);

        // Exclus : non vérifié, invité, professeur, admin, rôles invalides
        DatabaseTestHelper::insertUser($this->pdo, 'unv@etu.univ-amu.fr', 'unv', 'Pass1234', verified: false, role: User::ROLE_STUDENT);
        DatabaseTestHelper::insertUser($this->pdo, 'inv@etu.univ-amu.fr', null, null, verified: false, role: User::ROLE_STUDENT, activationToken: hash('sha256', 't'));
        DatabaseTestHelper::insertUser($this->pdo, 'prof@univ-amu.fr', 'prof', 'Pass1234', verified: true, role: User::ROLE_TEACHER);
        DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'admin', 'Pass1234', verified: true, role: User::ROLE_ADMIN);
        DatabaseTestHelper::insertUser($this->pdo, 'r0@univ-amu.fr', 'r0', 'Pass1234', verified: true, role: 0);
        DatabaseTestHelper::insertUser($this->pdo, 'r4@univ-amu.fr', 'r4', 'Pass1234', verified: true, role: 4);

        $students = $this->repo->findAllStudents();
        $this->assertSame([$sNullA, $sNullB, $sAlice, $sZoe], array_map(fn(User $u) => $u->id, $students));

        $brokenRepo = new UserRepository(DatabaseTestHelper::createBrokenPdo());
        $this->expectException(PDOException::class);
        $brokenRepo->findAllStudents();
    }
}
