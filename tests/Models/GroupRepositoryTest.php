<?php

declare(strict_types=1);

use App\Models\GroupRepository;
use App\Models\StudentGroup;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class GroupRepositoryTest extends TestCase
{
    private PDO $pdo;
    private GroupRepository $repo;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo();
        $this->repo = new GroupRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testFindAllAndFindByTypeOnEmptyDatabaseReturnEmptyArrays(): void
    {
        $this->assertSame([], $this->repo->findAll());
        $this->assertSame([], $this->repo->findByType('TD'));
        $this->assertSame([], $this->repo->findByType('TP'));
        $this->assertSame([], $this->repo->findByType('UNKNOWN'));
    }

    public function testCreateAndFindAllOrdersTdBeforeTpThenAlphabeticallyByName(): void
    {
        $tdB = $this->repo->create('TD2', 'TD');
        $tdA = $this->repo->create('TD1', 'TD');
        $tpB = $this->repo->create('TP1B', 'TP', $tdA);
        $tpA = $this->repo->create('TP1A', 'TP', $tdA);

        $this->assertGreaterThan(0, $tdB);
        $this->assertGreaterThan($tdB, $tdA);

        $all = $this->repo->findAll();
        $this->assertSame(['TD1', 'TD2', 'TP1A', 'TP1B'], array_map(fn(StudentGroup $g) => $g->name, $all));
        $this->assertSame([$tdA, $tdB, $tpA, $tpB], array_map(fn(StudentGroup $g) => $g->id, $all));

        // Statut par défaut : provisional
        foreach ($all as $g) {
            $this->assertSame('provisional', $g->status);
        }

        $tds = $this->repo->findByType('TD');
        $this->assertSame(['TD1', 'TD2'], array_map(fn(StudentGroup $g) => $g->name, $tds));

        $tps = $this->repo->findByType('TP');
        $this->assertSame(['TP1A', 'TP1B'], array_map(fn(StudentGroup $g) => $g->name, $tps));
        $this->assertSame($tdA, $tps[0]->parent_id);
        $this->assertSame($tdA, $tps[1]->parent_id);
    }

    public function testFindByIdReturnsHydratedGroupOrNull(): void
    {
        $tdId = $this->repo->create('TD Alpha', 'TD');
        $tpId = DatabaseTestHelper::insertGroup($this->pdo, 'TP Alpha-1', 'TP', $tdId, 'final');

        $td = $this->repo->findById($tdId);
        $this->assertInstanceOf(StudentGroup::class, $td);
        $this->assertSame($tdId, $td->id);
        $this->assertSame('TD Alpha', $td->name);
        $this->assertSame('TD', $td->type);
        $this->assertNull($td->parent_id);
        $this->assertSame('provisional', $td->status);

        $tp = $this->repo->findById($tpId);
        $this->assertInstanceOf(StudentGroup::class, $tp);
        $this->assertSame($tdId, $tp->parent_id);
        $this->assertSame('final', $tp->status);

        $this->assertNull($this->repo->findById(0));
        $this->assertNull($this->repo->findById(-10));
        $this->assertNull($this->repo->findById(999999));
    }

    public function testCreateAllowsDuplicateNamesAndProtectsAgainstSqlInjection(): void
    {
        // Documente l'absence de contrainte UNIQUE sur student_groups.name
        $id1 = $this->repo->create('TD1', 'TD');
        $id2 = $this->repo->create('TD1', 'TD');
        $this->assertNotSame($id1, $id2);

        $payload = "TD'; DROP TABLE student_groups; --";
        $idSqli = $this->repo->create($payload, 'TD');
        $this->assertSame($payload, $this->repo->findById($idSqli)?->name);

        // findByType résiste aussi aux injections SQL et est sensible à la casse
        $this->assertSame([], $this->repo->findByType("' OR '1'='1"));
        $this->assertSame([], $this->repo->findByType('td'));
        $this->assertCount(3, $this->repo->findAll());
    }

    public function testCreateRejectsInvalidParentForeignKeyAndInvalidType(): void
    {
        $caughtFk = false;
        try {
            $this->repo->create('TP Orphelin', 'TP', 99999);
        } catch (PDOException) {
            $caughtFk = true;
        }
        $this->assertTrue($caughtFk, 'Un parent_id inexistant doit violer la clé étrangère fk_group_parent');

        $caughtType = false;
        try {
            $this->repo->create('CM1', 'CM');
        } catch (PDOException) {
            $caughtType = true;
        }
        $this->assertTrue($caughtType, 'Un type hors TD/TP doit violer la contrainte CHECK/ENUM');
    }

    public function testDeleteCascadesToChildTpsAndMemberships(): void
    {
        $tdId = $this->repo->create('TD1', 'TD');
        $tpA = $this->repo->create('TP1A', 'TP', $tdId);
        $tpB = $this->repo->create('TP1B', 'TP', $tdId);
        $otherTd = $this->repo->create('TD2', 'TD');

        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);
        $s2 = DatabaseTestHelper::insertUser($this->pdo, 's2@etu.univ-amu.fr', 's2', 'Pass1234', verified: true, role: 1);
        $this->repo->assignStudent($s1, $tpA);
        $this->repo->assignStudent($s2, $otherTd);

        // Supprimer un TP retire l'élève du TP mais le laisse dans le TD parent
        $this->assertTrue($this->repo->delete($tpA));
        $this->assertNull($this->repo->findById($tpA));
        $this->assertSame(0, $this->repo->countMembers($tpA));
        $this->assertSame(1, $this->repo->countMembers($tdId));
        $this->assertSame([$s1 => $tdId, $s2 => $otherTd], $this->repo->findStudentGroupMap());

        // Supprimer un TD supprime ses TP enfants et toutes ses affectations en cascade
        $this->assertTrue($this->repo->delete($tdId));
        $this->assertNull($this->repo->findById($tdId));
        $this->assertNull($this->repo->findById($tpB));
        $this->assertSame(0, $this->repo->countMembers($tdId));
        $this->assertSame([$s2 => $otherTd], $this->repo->findStudentGroupMap());

        // Suppression d'un groupe inexistant renvoie false
        $this->assertFalse($this->repo->delete($tdId));
        $this->assertFalse($this->repo->delete(999999));

        // Documente l'absence de garde empêchant la suppression d'un groupe en statut 'final'
        $finalId = DatabaseTestHelper::insertGroup($this->pdo, 'TD Final', 'TD', null, 'final');
        $this->assertTrue($this->repo->delete($finalId));
        $this->assertNull($this->repo->findById($finalId));
    }

    public function testDeletingUserCascadesOutOfGroupMembers(): void
    {
        $tdId = $this->repo->create('TD1', 'TD');
        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);
        $this->repo->assignStudent($s1, $tdId);
        $this->assertSame(1, $this->repo->countMembers($tdId));

        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $s1]);

        $this->assertSame(0, $this->repo->countMembers($tdId));
        $this->assertSame([], $this->repo->findMembers($tdId));
        $this->assertSame([], $this->repo->findStudentGroupMap());
    }

    public function testUpdateStatusTogglesAndDocumentsNonExistentTrueAndInvalidFalse(): void
    {
        $tdId = $this->repo->create('TD1', 'TD');
        $this->assertSame('provisional', $this->repo->findById($tdId)?->status);

        $this->assertTrue($this->repo->updateStatus($tdId, 'final'));
        $this->assertSame('final', $this->repo->findById($tdId)?->status);

        // Idempotent
        $this->assertTrue($this->repo->updateStatus($tdId, 'final'));
        $this->assertSame('final', $this->repo->findById($tdId)?->status);

        // Retour en provisoire
        $this->assertTrue($this->repo->updateStatus($tdId, 'provisional'));
        $this->assertSame('provisional', $this->repo->findById($tdId)?->status);

        // Documente l'anomalie : updateStatus() renvoie execute() (true) au lieu de rowCount() > 0 sur ID inexistant
        $this->assertTrue($this->repo->updateStatus(999999, 'final'));

        // Statut invalide viole CHECK/ENUM à l'exécution -> attrapé et renvoie false
        $this->assertFalse($this->repo->updateStatus($tdId, 'invalid_status'));
        $this->assertSame('provisional', $this->repo->findById($tdId)?->status);
    }

    public function testFinalizeAllUpdatesOnlyProvisionalGroupsAndCatchesExecuteFailure(): void
    {
        // Table vide -> true
        $this->assertTrue($this->repo->finalizeAll());

        $g1 = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD', null, 'provisional');
        $g2 = DatabaseTestHelper::insertGroup($this->pdo, 'TD2', 'TD', null, 'final');
        $g3 = DatabaseTestHelper::insertGroup($this->pdo, 'TP1A', 'TP', $g1, 'provisional');

        $this->assertTrue($this->repo->finalizeAll());
        $this->assertSame('final', $this->repo->findById($g1)?->status);
        $this->assertSame('final', $this->repo->findById($g2)?->status);
        $this->assertSame('final', $this->repo->findById($g3)?->status);

        // Idempotent quand tous sont déjà définitifs
        $this->assertTrue($this->repo->finalizeAll());

        // Si un trigger fait échouer execute(), finalizeAll() attrape PDOException et renvoie false
        $this->pdo->exec(<<<'SQL'
            CREATE TRIGGER fail_group_update
            BEFORE UPDATE ON student_groups
            BEGIN
                SELECT RAISE(ABORT, 'simulated failure');
            END;
        SQL);
        DatabaseTestHelper::insertGroup($this->pdo, 'TD3', 'TD', null, 'provisional');
        $this->assertFalse($this->repo->finalizeAll());
        $this->assertFalse($this->repo->updateStatus($g1, 'provisional'));
    }

    public function testCountMembersAndFindMembersHydrateAndSortCorrectly(): void
    {
        $tdId = $this->repo->create('TD1', 'TD');
        $this->assertSame(0, $this->repo->countMembers($tdId));
        $this->assertSame(0, $this->repo->countMembers(999999));
        $this->assertSame([], $this->repo->findMembers($tdId));
        $this->assertSame([], $this->repo->findMembers(999999));

        $uZ = DatabaseTestHelper::insertUser($this->pdo, 'z@etu.univ-amu.fr', 'zoe', 'Pass1234', verified: true, role: 1);
        $uA = DatabaseTestHelper::insertUser($this->pdo, 'a@etu.univ-amu.fr', 'alice', 'Pass1234', verified: true, role: 1);
        $uNull1 = DatabaseTestHelper::insertUser($this->pdo, 'b@etu.univ-amu.fr', null, null, verified: false, role: 1, createdAt: null, activationExpiresAt: '2026-12-31 23:59:59');
        $uNull2 = DatabaseTestHelper::insertUser($this->pdo, 'c@univ-amu.fr', null, null, verified: true, role: 2);
        // Mot de passe chaîne vide '' distinct de NULL
        $this->pdo->exec("UPDATE users SET password = '' WHERE id = {$uNull2}");

        DatabaseTestHelper::insertGroupMember($this->pdo, $tdId, $uZ);
        DatabaseTestHelper::insertGroupMember($this->pdo, $tdId, $uA);
        DatabaseTestHelper::insertGroupMember($this->pdo, $tdId, $uNull1);
        DatabaseTestHelper::insertGroupMember($this->pdo, $tdId, $uNull2);

        $this->assertSame(4, $this->repo->countMembers($tdId));
        $members = $this->repo->findMembers($tdId);

        // NULL en premier (trié par email), puis 'alice', puis 'zoe'
        $this->assertSame([$uNull1, $uNull2, $uA, $uZ], array_map(fn(User $u) => $u->id, $members));

        $m0 = $members[0];
        $this->assertNull($m0->passwordHash);
        $this->assertNull($m0->login);
        $this->assertNull($m0->createdAt);
        $this->assertSame('2026-12-31 23:59:59', $m0->activationExpiresAt);
        $this->assertFalse($m0->verified);

        $m1 = $members[1];
        $this->assertSame('', $m1->passwordHash);
        $this->assertTrue($m1->verified);
        $this->assertSame(2, $m1->role);
    }

    public function testAssignStudentAndFindStudentGroupMapHandleTdTpMovesAndIdempotency(): void
    {
        $td1 = $this->repo->create('TD1', 'TD');
        $tp1a = $this->repo->create('TP1A', 'TP', $td1);
        $tp1b = $this->repo->create('TP1B', 'TP', $td1);
        $td2 = $this->repo->create('TD2', 'TD');
        $tp2a = $this->repo->create('TP2A', 'TP', $td2);
        $tpOrphan = DatabaseTestHelper::insertGroup($this->pdo, 'TP Solo', 'TP', null, 'provisional');
        $tdFinal = DatabaseTestHelper::insertGroup($this->pdo, 'TD Final', 'TD', null, 'final');

        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);

        // 1. Affectation à un TD seul
        $this->assertTrue($this->repo->assignStudent($s1, $td1));
        $this->assertSame(1, $this->repo->countMembers($td1));
        $this->assertSame([$s1 => $td1], $this->repo->findStudentGroupMap());

        // 2. Déplacement vers un TP du même TD : inscrit dans TP1A ET TD1, map renvoie TP1A
        $this->assertTrue($this->repo->assignStudent($s1, $tp1a));
        $this->assertSame(1, $this->repo->countMembers($td1));
        $this->assertSame(1, $this->repo->countMembers($tp1a));
        $this->assertSame([$s1 => $tp1a], $this->repo->findStudentGroupMap());

        // 3. Ré-affectation au même TP (idempotent)
        $this->assertTrue($this->repo->assignStudent($s1, $tp1a));
        $this->assertSame(1, $this->repo->countMembers($td1));
        $this->assertSame(1, $this->repo->countMembers($tp1a));

        // 4. Changement de TP dans le même TD (TP1A -> TP1B)
        $this->assertTrue($this->repo->assignStudent($s1, $tp1b));
        $this->assertSame(0, $this->repo->countMembers($tp1a));
        $this->assertSame(1, $this->repo->countMembers($tp1b));
        $this->assertSame(1, $this->repo->countMembers($td1));
        $this->assertSame([$s1 => $tp1b], $this->repo->findStudentGroupMap());

        // 5. Changement de TD/TP (TP1B -> TP2A) : nettoie TP1B et TD1
        $this->assertTrue($this->repo->assignStudent($s1, $tp2a));
        $this->assertSame(0, $this->repo->countMembers($td1));
        $this->assertSame(0, $this->repo->countMembers($tp1b));
        $this->assertSame(1, $this->repo->countMembers($td2));
        $this->assertSame(1, $this->repo->countMembers($tp2a));
        $this->assertSame([$s1 => $tp2a], $this->repo->findStudentGroupMap());

        // 6. Retour vers le TD parent seul (TP2A -> TD2) : retire TP2A, garde TD2
        $this->assertTrue($this->repo->assignStudent($s1, $td2));
        $this->assertSame(0, $this->repo->countMembers($tp2a));
        $this->assertSame(1, $this->repo->countMembers($td2));
        $this->assertSame([$s1 => $td2], $this->repo->findStudentGroupMap());

        // 7. TP sans parent_id : n'insère qu'une seule ligne
        $this->assertTrue($this->repo->assignStudent($s1, $tpOrphan));
        $this->assertSame(1, $this->repo->countMembers($tpOrphan));
        $this->assertSame(0, $this->repo->countMembers($td2));

        // 8. Groupe définitif : aucune garde ne bloque l'affectation
        $this->assertTrue($this->repo->assignStudent($s1, $tdFinal));
        $this->assertSame([$s1 => $tdFinal], $this->repo->findStudentGroupMap());
    }

    public function testFindStudentGroupMapPrioritizesTpRegardlessOfInsertOrder(): void
    {
        $td1 = $this->repo->create('TD1', 'TD');
        $tp1a = $this->repo->create('TP1A', 'TP', $td1);
        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);

        // Insère TP avant TD
        DatabaseTestHelper::insertGroupMember($this->pdo, $tp1a, $s1);
        DatabaseTestHelper::insertGroupMember($this->pdo, $td1, $s1);

        $this->assertSame([$s1 => $tp1a], $this->repo->findStudentGroupMap());
    }

    public function testCreateAllowsTdWithParentIdAndMapHandlesMultipleStudents(): void
    {
        // Documente l'absence de contrainte CHECK empêchant un TD d'avoir un parent_id
        $tdRoot = $this->repo->create('TD1', 'TD');
        $tdChild = $this->repo->create('TD2', 'TD', $tdRoot);
        $this->assertSame($tdRoot, $this->repo->findById($tdChild)?->parent_id);

        $tp = $this->repo->create('TP1A', 'TP', $tdRoot);
        $s1 = DatabaseTestHelper::insertUser($this->pdo, 'm1@etu.univ-amu.fr', 'm1', 'Pass1234', verified: true, role: 1);
        $s2 = DatabaseTestHelper::insertUser($this->pdo, 'm2@etu.univ-amu.fr', 'm2', 'Pass1234', verified: true, role: 1);
        DatabaseTestHelper::insertUser($this->pdo, 'm3@etu.univ-amu.fr', 'm3', 'Pass1234', verified: true, role: 1);

        $this->repo->assignStudent($s1, $tdRoot);
        $this->repo->assignStudent($s2, $tp);

        $this->assertSame([$s1 => $tdRoot, $s2 => $tp], $this->repo->findStudentGroupMap());
    }

    public function testAssignStudentFailureRollsBackAndPreservesExistingMembership(): void
    {
        $td1 = $this->repo->create('TD1', 'TD');
        $selfTp = $this->repo->create('TP Self', 'TP', $td1);
        // Corrompt le TP en auto-référence (parent_id = id) pour provoquer une collision PK lors du 2e INSERT
        $this->pdo->exec("UPDATE student_groups SET parent_id = {$selfTp} WHERE id = {$selfTp}");

        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);
        $this->assertTrue($this->repo->assignStudent($s1, $td1));

        // Groupe inexistant -> false, affectation précédente intacte
        $this->assertFalse($this->repo->assignStudent($s1, 999999));
        $this->assertSame([$s1 => $td1], $this->repo->findStudentGroupMap());
        $this->assertFalse($this->pdo->inTransaction());

        // Utilisateur inexistant -> FK échoue, false, transaction annulée
        $this->assertFalse($this->repo->assignStudent(999999, $td1));
        $this->assertSame(1, $this->repo->countMembers($td1));
        $this->assertFalse($this->pdo->inTransaction());

        // Collision PK sur le 2e INSERT -> rollback restaure l'appartenance à TD1
        $this->assertFalse($this->repo->assignStudent($s1, $selfTp));
        $this->assertSame([$s1 => $td1], $this->repo->findStudentGroupMap());
        $this->assertSame(0, $this->repo->countMembers($selfTp));
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testRemoveStudentClearsAllMembershipsAndReturnsRowCountBoolean(): void
    {
        $td1 = $this->repo->create('TD1', 'TD');
        $tp1a = $this->repo->create('TP1A', 'TP', $td1);
        $s1 = DatabaseTestHelper::insertUser($this->pdo, 's1@etu.univ-amu.fr', 's1', 'Pass1234', verified: true, role: 1);

        $this->assertFalse($this->repo->removeStudent($s1));
        $this->assertFalse($this->repo->removeStudent(999999));

        $this->repo->assignStudent($s1, $tp1a);
        $this->assertTrue($this->repo->removeStudent($s1));
        $this->assertSame(0, $this->repo->countMembers($td1));
        $this->assertSame(0, $this->repo->countMembers($tp1a));
        $this->assertSame([], $this->repo->findStudentGroupMap());

        // Deuxième appel -> false
        $this->assertFalse($this->repo->removeStudent($s1));
    }

    public function testBrokenPdoPropagatesPdoExceptionOnAllPrepareCalls(): void
    {
        $broken = new GroupRepository(DatabaseTestHelper::createBrokenPdo());

        $calls = [
            'findAll'             => fn() => $broken->findAll(),
            'findByType'          => fn() => $broken->findByType('TD'),
            'findById'            => fn() => $broken->findById(1),
            'create'              => fn() => $broken->create('TD1', 'TD'),
            'delete'              => fn() => $broken->delete(1),
            // Documente que prepare() est hors try/catch sur updateStatus() et finalizeAll()
            'updateStatus'        => fn() => $broken->updateStatus(1, 'final'),
            'finalizeAll'         => fn() => $broken->finalizeAll(),
            'countMembers'        => fn() => $broken->countMembers(1),
            'findMembers'         => fn() => $broken->findMembers(1),
            'findStudentGroupMap' => fn() => $broken->findStudentGroupMap(),
            'assignStudent'       => fn() => $broken->assignStudent(1, 1),
            'removeStudent'       => fn() => $broken->removeStudent(1),
        ];

        foreach ($calls as $name => $call) {
            $threw = false;
            try {
                $call();
            } catch (PDOException) {
                $threw = true;
            }
            $this->assertTrue($threw, "GroupRepository::{$name}() devrait propager PDOException sur BDD sans tables");
        }
    }
}
