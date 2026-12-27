<?php

declare(strict_types=1);

use App\Controller\AdminGroupController;
use App\Core\Csrf;
use App\Core\Request;
use App\Models\GroupRepository;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class AdminGroupControllerTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $users;
    private GroupRepository $groups;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo();
        $this->users = new UserRepository($this->pdo);
        $this->groups = new GroupRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    private function makeController(string $currentPath = '/admin/groups'): AdminGroupController
    {
        return new AdminGroupController(
            $this->users,
            $this->groups,
            DatabaseTestHelper::createView(['currentPath' => $currentPath])
        );
    }

    private function actAsAdmin(bool $verified = true): int
    {
        $adminId = DatabaseTestHelper::insertUser(
            $this->pdo,
            'admin@univ-amu.fr',
            'admin_boss',
            'AdminPass123',
            verified: $verified,
            role: 3
        );
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr', 'role' => 3];

        return $adminId;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $get
     */
    private function postRequest(string $path, array $post = [], array $get = [], bool $withCsrf = true): Request
    {
        $_POST = $post;
        if ($withCsrf) {
            $token = Csrf::token();
            $_POST['csrf'] = $token;
            $post['csrf'] = $token;
        }

        return new Request($get, $post, ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function allActionsProvider(): array
    {
        return [
            'index'         => ['index', 'GET', '/admin/groups'],
            'createGroup'   => ['createGroup', 'POST', '/admin/groups/create'],
            'deleteGroup'   => ['deleteGroup', 'POST', '/admin/groups/delete'],
            'assignStudent' => ['assignStudent', 'POST', '/admin/groups/assign'],
            'updateStatus'  => ['updateStatus', 'POST', '/admin/groups/status'],
        ];
    }

    #[DataProvider('allActionsProvider')]
    public function testGuestsAndStaleSessionsRedirectToLoginOnEveryAction(string $action, string $method, string $path): void
    {
        $req = new Request([], [], ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path]);

        // Visiteur anonyme
        $rGuest = $this->makeController($path)->{$action}($req);
        $this->assertSame(302, $rGuest->getStatusCode());
        $this->assertSame('/login', $rGuest->getHeaders()['Location'] ?? null);

        // Session sans clé id
        $_SESSION['user'] = ['email' => 'noid@univ-amu.fr', 'role' => 3];
        $rNoId = $this->makeController($path)->{$action}($req);
        $this->assertSame(302, $rNoId->getStatusCode());
        $this->assertSame('/login', $rNoId->getHeaders()['Location'] ?? null);

        // Session avec ID inexistant / périmé
        $_SESSION['user'] = ['id' => 99999, 'email' => 'deleted@univ-amu.fr', 'role' => 3];
        $rStale = $this->makeController($path)->{$action}($req);
        $this->assertSame(302, $rStale->getStatusCode());
        $this->assertSame('/login', $rStale->getHeaders()['Location'] ?? null);

        // Session avec ID non numérique -> casté en 0 -> introuvable -> /login
        $_SESSION['user'] = ['id' => 'abc', 'email' => 'bad@univ-amu.fr', 'role' => 3];
        $rNonNum = $this->makeController($path)->{$action}($req);
        $this->assertSame(302, $rNonNum->getStatusCode());
        $this->assertSame('/login', $rNonNum->getHeaders()['Location'] ?? null);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function nonAdminRolesProvider(): array
    {
        return [
            'role 0'  => [0],
            'role 1'  => [1],
            'role 2'  => [2],
            'role 4'  => [4],
            'role -1' => [-1],
        ];
    }

    #[DataProvider('nonAdminRolesProvider')]
    public function testNonAdminsRedirectToHomeEvenWithSpoofedSessionRole(int $role): void
    {
        $actorId = DatabaseTestHelper::insertUser($this->pdo, 'actor@univ-amu.fr', 'actor', 'Pass1234', verified: true, role: $role);
        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $studentId = DatabaseTestHelper::insertUser($this->pdo, 'stu@etu.univ-amu.fr', 'stu', 'Pass1234', verified: true, role: 1);

        // Même si $_SESSION['user']['role'] est falsifié à 3, requireAdmin() relit la BDD
        $_SESSION['user'] = ['id' => $actorId, 'email' => 'actor@univ-amu.fr', 'role' => 3];

        $controller = $this->makeController();
        $rIndex = $controller->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']));
        $rCreate = $controller->createGroup($this->postRequest('/admin/groups/create', ['name' => 'HACK', 'type' => 'TD']));
        $rDelete = $controller->deleteGroup($this->postRequest('/admin/groups/delete', ['group_id' => (string) $tdId]));
        $rAssign = $controller->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $studentId, 'group_id' => (string) $tdId]));
        $rStatus = $controller->updateStatus($this->postRequest('/admin/groups/status', ['action' => 'finalize_all']));

        foreach ([$rIndex, $rCreate, $rDelete, $rAssign, $rStatus] as $resp) {
            $this->assertSame(302, $resp->getStatusCode());
            $this->assertSame('/', $resp->getHeaders()['Location'] ?? null);
        }

        // Aucun effet de bord en base
        $this->assertCount(1, $this->groups->findAll());
        $this->assertSame('provisional', $this->groups->findById($tdId)?->status);
        $this->assertSame([], $this->groups->findStudentGroupMap());
    }

    public function testUnverifiedAdminIsCurrentlyAllowedToAccessIndex(): void
    {
        // Documente l'absence de garde $user->verified dans AdminGroupController::requireAdmin()
        $this->actAsAdmin(verified: false);

        $response = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Gestion des groupes', $response->getContent());
    }

    public function testAllPostActionsRejectMissingAndInvalidCsrfWithoutSideEffects(): void
    {
        $this->actAsAdmin();
        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $studentId = DatabaseTestHelper::insertUser($this->pdo, 'stu@etu.univ-amu.fr', 'stu', 'Pass1234', verified: true, role: 1);

        $cases = [
            ['createGroup', '/admin/groups/create', ['name' => 'TD2', 'type' => 'TD']],
            ['deleteGroup', '/admin/groups/delete', ['group_id' => (string) $tdId]],
            ['assignStudent', '/admin/groups/assign', ['user_id' => (string) $studentId, 'group_id' => (string) $tdId]],
            ['updateStatus', '/admin/groups/status', ['action' => 'finalize_all']],
        ];

        foreach ($cases as [$method, $path, $payload]) {
            // Sans jeton
            $rMissing = $this->makeController($path)->{$method}($this->postRequest($path, $payload, [], withCsrf: false));
            $this->assertSame(200, $rMissing->getStatusCode());
            $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rMissing->getContent());

            // Mauvais jeton
            $rWrong = $this->makeController($path)->{$method}($this->postRequest($path, $payload + ['csrf' => 'bad-token'], [], withCsrf: false));
            $this->assertSame(200, $rWrong->getStatusCode());
            $this->assertStringContainsString('Session expirée, veuillez réessayer.', $rWrong->getContent());
        }

        $this->assertCount(1, $this->groups->findAll());
        $this->assertSame('provisional', $this->groups->findById($tdId)?->status);
        $this->assertSame([], $this->groups->findStudentGroupMap());
    }

    public function testIndexRendersEmptyAndPopulatedStatesAndExcludesNonVerifiedStudents(): void
    {
        $this->actAsAdmin();

        $emptyHtml = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']))->getContent();
        $this->assertStringContainsString('Groupes existants (0)', $emptyHtml);
        $this->assertStringContainsString('Aucun groupe créé pour le moment.', $emptyHtml);
        $this->assertStringContainsString('Assigner les élèves (0)', $emptyHtml);
        $this->assertStringContainsString('Aucun élève vérifié pour le moment.', $emptyHtml);
        // Régression PR #80 : noindex n'est plus émis par Layout
        $this->assertStringNotContainsString('noindex, nofollow', $emptyHtml);

        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD', null, 'provisional');
        $tpId = DatabaseTestHelper::insertGroup($this->pdo, 'TP1A', 'TP', $tdId, 'final');
        $s1 = DatabaseTestHelper::insertUser($this->pdo, 'alice@etu.univ-amu.fr', 'alice', 'Pass1234', verified: true, role: 1);
        DatabaseTestHelper::insertUser($this->pdo, 'unv@etu.univ-amu.fr', 'unv', 'Pass1234', verified: false, role: 1);
        DatabaseTestHelper::insertUser($this->pdo, 'prof@univ-amu.fr', 'prof', 'Pass1234', verified: true, role: 2);
        $this->groups->assignStudent($s1, $tpId);

        $html = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']))->getContent();
        $this->assertStringContainsString('Groupes existants (2)', $html);
        $this->assertStringContainsString('Assigner les élèves (1)', $html);
        $this->assertStringContainsString('<td>Provisoire</td>', $html);
        $this->assertStringContainsString('<td>Définitif</td>', $html);
        $this->assertStringContainsString('alice@etu.univ-amu.fr', $html);
        $this->assertStringNotContainsString('unv@etu.univ-amu.fr', $html);
        $this->assertStringNotContainsString('prof@univ-amu.fr', $html);
        // TP1A doit être pré-sélectionné pour alice
        $this->assertStringContainsString('<option value="' . $tpId . '" selected>TP1A (TP - TD1)</option>', $html);
    }

    public function testCreateGroupValidatesNamesTypesParentsAndBoundaries(): void
    {
        $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/create');

        // Création TD valide avec espaces superflus et parent_id ignoré
        $rTd = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
            'name'      => '  TD1  ',
            'type'      => 'TD',
            'parent_id' => 'invalid-ignored',
        ]));
        $this->assertSame(200, $rTd->getStatusCode());
        $this->assertStringContainsString('Le groupe « TD1 » a été créé en statut provisoire.', $rTd->getContent());
        $tds = $this->groups->findByType('TD');
        $this->assertCount(1, $tds);
        $tdId = $tds[0]->id;
        $this->assertNull($tds[0]->parent_id);

        // Création TP valide rattaché à TD1
        $rTp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
            'name'      => 'TP1A',
            'type'      => 'TP',
            'parent_id' => (string) $tdId,
        ]));
        $this->assertStringContainsString('Le groupe « TP1A » a été créé en statut provisoire.', $rTp->getContent());
        $tpId = $this->groups->findByType('TP')[0]->id;

        // Bornes de longueur : 1 char, 50 ASCII, 50 multibyte, 50 + espaces trimés
        foreach (['A', str_repeat('X', 50), str_repeat('é', 50), '  ' . str_repeat('Z', 50) . '  '] as $validName) {
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
                'name' => $validName,
                'type' => 'TD',
            ]));
            $this->assertStringContainsString('a été créé en statut provisoire.', $resp->getContent());
        }

        // Doublon accepté (absence de contrainte UNIQUE)
        $rDup = $ctrl->createGroup($this->postRequest('/admin/groups/create', ['name' => 'TD1', 'type' => 'TD']));
        $this->assertStringContainsString('Le groupe « TD1 » a été créé en statut provisoire.', $rDup->getContent());

        // Noms invalides : vide, espaces, 51 ASCII, 51 multibyte
        foreach (['', '   ', str_repeat('X', 51), str_repeat('é', 51)] as $badName) {
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
                'name' => $badName,
                'type' => 'TD',
            ]));
            $this->assertStringContainsString('Le nom du groupe doit contenir entre 1 et 50 caractères.', $resp->getContent());
        }

        // Perte de saisie en cas d'erreur de validation (le nom n'est pas ré-injecté dans le champ value)
        $rLoss = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
            'name' => 'TD_KEEP_ME',
            'type' => 'INVALID',
        ]));
        $this->assertStringContainsString('Type de groupe invalide (TD ou TP attendu).', $rLoss->getContent());
        $this->assertStringNotContainsString('value="TD_KEEP_ME"', $rLoss->getContent());

        // Types invalides (sensible à la casse)
        foreach (['', 'td', 'tp', ' TD ', 'CM', '1'] as $badType) {
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
                'name' => 'TD_TEST',
                'type' => $badType,
            ]));
            $this->assertStringContainsString('Type de groupe invalide (TD ou TP attendu).', $resp->getContent());
        }

        // TP avec parent_id manquant / invalide / tableau
        foreach ([null, '', '0', '-1', 'abc', '1.5', '1abc', ['1']] as $badParent) {
            $post = ['name' => 'TP_BAD', 'type' => 'TP'];
            if ($badParent !== null) {
                $post['parent_id'] = $badParent;
            }
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', $post));
            $this->assertStringContainsString('Un groupe de TP doit être rattaché à un groupe de TD.', $resp->getContent());
        }

        // TP avec parent_id inexistant ou pointant vers un autre TP
        foreach ([99999, $tpId] as $wrongParent) {
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
                'name'      => 'TP_BAD',
                'type'      => 'TP',
                'parent_id' => (string) $wrongParent,
            ]));
            $this->assertStringContainsString('Le groupe de TD parent sélectionné est introuvable.', $resp->getContent());
        }

        // Fallback query string sur POST (Request::get() lit GET si POST absent)
        $rQs = $ctrl->createGroup($this->postRequest('/admin/groups/create', [], ['name' => 'TD_QS', 'type' => 'TD']));
        $this->assertStringContainsString('Le groupe « TD_QS » a été créé en statut provisoire.', $rQs->getContent());

        // Échappement XSS sur le nom du groupe
        $rXss = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
            'name' => '<script>alert(1)</script>',
            'type' => 'TD',
        ]));
        $this->assertStringNotContainsString('<script>alert(1)</script>', $rXss->getContent());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $rXss->getContent());
    }

    public function testCreateGroupHandlesZeroNameStringAsValid(): void
    {
        $this->actAsAdmin();
        $resp = $this->makeController()->createGroup($this->postRequest('/admin/groups/create', [
            'name' => '0',
            'type' => 'TD',
        ]));
        $this->assertStringContainsString('Le groupe « 0 » a été créé en statut provisoire.', $resp->getContent());
    }

    public function testDeleteGroupHandlesValidCascadeInvalidAndMissingIds(): void
    {
        $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/delete');

        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $tpId = DatabaseTestHelper::insertGroup($this->pdo, 'TP1A', 'TP', $tdId);
        $finalId = DatabaseTestHelper::insertGroup($this->pdo, 'TD Final', 'TD', null, 'final');

        foreach ([null, '', '0', '-3', 'abc', '1.2', ['1'], '99999'] as $badId) {
            $post = $badId !== null ? ['group_id' => $badId] : [];
            $resp = $ctrl->deleteGroup($this->postRequest('/admin/groups/delete', $post));
            $this->assertStringContainsString('Groupe introuvable ou impossible à supprimer.', $resp->getContent());
        }

        // Suppression du TD supprime aussi son TP enfant
        $rOk = $ctrl->deleteGroup($this->postRequest('/admin/groups/delete', ['group_id' => (string) $tdId]));
        $this->assertStringContainsString('Le groupe a été supprimé.', $rOk->getContent());
        $this->assertNull($this->groups->findById($tdId));
        $this->assertNull($this->groups->findById($tpId));

        // Suppression d'un groupe final autorisée (pas de garde métier)
        $rFinal = $ctrl->deleteGroup($this->postRequest('/admin/groups/delete', ['group_id' => (string) $finalId]));
        $this->assertStringContainsString('Le groupe a été supprimé.', $rFinal->getContent());
    }

    public function testAssignStudentHandlesAssignMoveRemoveOmittedGroupAndUnverifiedStudent(): void
    {
        $adminId = $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/assign');

        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $tpId = DatabaseTestHelper::insertGroup($this->pdo, 'TP1A', 'TP', $tdId);

        $studentId = DatabaseTestHelper::insertUser($this->pdo, 'stu@etu.univ-amu.fr', 'stu_1', 'Pass1234', verified: true, role: 1);
        $noLoginStudentId = DatabaseTestHelper::insertUser($this->pdo, 'nologin@etu.univ-amu.fr', null, 'Pass1234', verified: true, role: 1);
        $unverifiedStudentId = DatabaseTestHelper::insertUser($this->pdo, 'unv@etu.univ-amu.fr', null, null, verified: false, role: 1);
        $teacherId = DatabaseTestHelper::insertUser($this->pdo, 'prof@univ-amu.fr', 'prof_1', 'Pass1234', verified: true, role: 2);

        // Paramètres invalides
        foreach ([
            [],
            ['user_id' => '0', 'group_id' => (string) $tdId],
            ['user_id' => '-1', 'group_id' => (string) $tdId],
            ['user_id' => 'abc', 'group_id' => (string) $tdId],
            ['user_id' => '1.5', 'group_id' => (string) $tdId],
            ['user_id' => ['1'], 'group_id' => (string) $tdId],
            ['user_id' => (string) $studentId, 'group_id' => ''],
            ['user_id' => (string) $studentId, 'group_id' => '-1'],
            ['user_id' => (string) $studentId, 'group_id' => 'abc'],
            ['user_id' => (string) $studentId, 'group_id' => ['1']],
        ] as $badPost) {
            $resp = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', $badPost));
            $this->assertStringContainsString('Données invalides.', $resp->getContent());
        }

        // Utilisateur inexistant, professeur ou admin -> Élève introuvable
        foreach ([99999, $teacherId, $adminId] as $nonStudentId) {
            $resp = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
                'user_id'  => (string) $nonStudentId,
                'group_id' => (string) $tdId,
            ]));
            $this->assertStringContainsString('Élève introuvable.', $resp->getContent());
        }

        // Affectation réussie vers un TP (inscrit aussi dans le TD parent)
        $rAssign = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $studentId,
            'group_id' => (string) $tpId,
        ]));
        $this->assertStringContainsString('Le groupe de stu_1 a été mis à jour.', $rAssign->getContent());
        $this->assertSame(1, $this->groups->countMembers($tpId));
        $this->assertSame(1, $this->groups->countMembers($tdId));
        $this->assertSame([$studentId => $tpId], $this->groups->findStudentGroupMap());

        // Groupe inexistant -> erreur avec apostrophe typographique, affectation précédente intacte
        $rNoGroup = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $studentId,
            'group_id' => '99999',
        ]));
        $this->assertStringContainsString('Impossible d’assigner cet élève (groupe introuvable).', $rNoGroup->getContent());
        $this->assertSame([$studentId => $tpId], $this->groups->findStudentGroupMap());

        // group_id OMIS -> vaut 0 par défaut et retire silencieusement l'élève !
        $rOmitted = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id' => (string) $studentId,
        ]));
        $this->assertStringContainsString('stu_1 a été retiré de son groupe.', $rOmitted->getContent());
        $this->assertSame([], $this->groups->findStudentGroupMap());

        // Retrait d'un élève sans groupe -> valeur de retour false ignorée, succès tout de même affiché
        $rRemoveAgain = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $studentId,
            'group_id' => '0',
        ]));
        $this->assertStringContainsString('stu_1 a été retiré de son groupe.', $rRemoveAgain->getContent());

        // Élève sans login : displayName() renvoie "Membre n°<id>"
        $rNoLogin = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $noLoginStudentId,
            'group_id' => (string) $tdId,
        ]));
        $this->assertStringContainsString("Le groupe de Membre n°{$noLoginStudentId} a été mis à jour.", $rNoLogin->getContent());

        // Documente l'anomalie : un élève NON vérifié (invité) peut être assigné via POST forgé
        $rUnv = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $unverifiedStudentId,
            'group_id' => (string) $tdId,
        ]));
        $this->assertStringContainsString("Le groupe de Membre n°{$unverifiedStudentId} a été mis à jour.", $rUnv->getContent());
        $this->assertSame($tdId, $this->groups->findStudentGroupMap()[$unverifiedStudentId] ?? null);
    }

    public function testAssignStudentEscapesXssInDisplayName(): void
    {
        $this->actAsAdmin();
        $tdId = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $xssId = DatabaseTestHelper::insertUser($this->pdo, 'xss@etu.univ-amu.fr', '<img src=x>', 'Pass1234', verified: true, role: 1);

        $resp = $this->makeController()->assignStudent($this->postRequest('/admin/groups/assign', [
            'user_id'  => (string) $xssId,
            'group_id' => (string) $tdId,
        ]));
        $this->assertStringNotContainsString('<img src=x>', $resp->getContent());
        $this->assertStringContainsString('&lt;img src=x&gt;', $resp->getContent());
    }

    public function testUpdateStatusHandlesSingleToggleFinalizeAllValidationAndDatabaseFailure(): void
    {
        $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/status');

        $g1 = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD', null, 'provisional');
        $g2 = DatabaseTestHelper::insertGroup($this->pdo, 'TD2', 'TD', null, 'provisional');

        // Données invalides (action différente de 'finalize_all' stricte)
        foreach ([
            [],
            ['group_id' => '0', 'status' => 'final'],
            ['group_id' => '-1', 'status' => 'final'],
            ['group_id' => 'abc', 'status' => 'final'],
            ['group_id' => (string) $g1, 'status' => ''],
            ['group_id' => (string) $g1, 'status' => 'FINAL'],
            ['group_id' => (string) $g1, 'status' => 'PROVISIONAL'],
            ['group_id' => (string) $g1, 'status' => 'draft'],
            ['group_id' => (string) $g1, 'status' => ' final '],
            ['action' => 'FINALIZE_ALL'],
            ['action' => 'other', 'group_id' => (string) $g1, 'status' => 'invalid'],
        ] as $badPost) {
            $resp = $ctrl->updateStatus($this->postRequest('/admin/groups/status', $badPost));
            $this->assertStringContainsString('Données invalides.', $resp->getContent());
        }

        // Passage individuel provisional -> final -> provisional
        $rFin = $ctrl->updateStatus($this->postRequest('/admin/groups/status', [
            'group_id' => (string) $g1,
            'status'   => 'final',
        ]));
        $this->assertStringContainsString('Le statut du groupe a été mis à jour.', $rFin->getContent());
        $this->assertSame('final', $this->groups->findById($g1)?->status);
        $this->assertSame('provisional', $this->groups->findById($g2)?->status);

        $rProv = $ctrl->updateStatus($this->postRequest('/admin/groups/status', [
            'group_id' => (string) $g1,
            'status'   => 'provisional',
        ]));
        $this->assertStringContainsString('Le statut du groupe a été mis à jour.', $rProv->getContent());
        $this->assertSame('provisional', $this->groups->findById($g1)?->status);

        // Documente le faux positif : group_id inexistant affiche tout de même le succès
        $rMissing = $ctrl->updateStatus($this->postRequest('/admin/groups/status', [
            'group_id' => '99999',
            'status'   => 'final',
        ]));
        $this->assertStringContainsString('Le statut du groupe a été mis à jour.', $rMissing->getContent());

        // action=finalize_all via query string a priorité sur group_id/status invalides
        $rAll = $ctrl->updateStatus($this->postRequest(
            '/admin/groups/status',
            ['group_id' => 'bad', 'status' => 'bad'],
            ['action' => 'finalize_all']
        ));
        $this->assertStringContainsString('Tous les groupes provisoires sont passés en statut définitif.', $rAll->getContent());
        $this->assertSame('final', $this->groups->findById($g1)?->status);
        $this->assertSame('final', $this->groups->findById($g2)?->status);

        // Simule un échec execute() sur UPDATE via trigger SQLite
        $this->pdo->exec(<<<'SQL'
            CREATE TRIGGER abort_status_update
            BEFORE UPDATE ON student_groups
            BEGIN
                SELECT RAISE(ABORT, 'update blocked');
            END;
        SQL);

        $rFailSingle = $ctrl->updateStatus($this->postRequest('/admin/groups/status', [
            'group_id' => (string) $g1,
            'status'   => 'provisional',
        ]));
        $this->assertStringContainsString('Impossible de mettre à jour le statut du groupe.', $rFailSingle->getContent());

        // Documente que updateStatus() ignore la valeur de retour false de finalizeAll()
        $rFailAll = $ctrl->updateStatus($this->postRequest('/admin/groups/status', ['action' => 'finalize_all']));
        $this->assertStringContainsString('Tous les groupes provisoires sont passés en statut définitif.', $rFailAll->getContent());
    }

    public function testCreateGroupPropagatesPdoExceptionWhenGroupsTableIsMissing(): void
    {
        $this->actAsAdmin();
        $brokenGroups = new GroupRepository(DatabaseTestHelper::createBrokenPdo());
        $ctrl = new AdminGroupController(
            $this->users,
            $brokenGroups,
            DatabaseTestHelper::createView(['currentPath' => '/admin/groups/create'])
        );

        $this->expectException(PDOException::class);
        $ctrl->createGroup($this->postRequest('/admin/groups/create', ['name' => 'TD1', 'type' => 'TD']));
    }

    public function testAuditEdgeCasesArrayPayloadsOverflowNbspAndLeadingZeros(): void
    {
        $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/create');
        DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');

        // Overflow entier et zéro en tête ('01') rejetés par filter_var(FILTER_VALIDATE_INT)
        foreach (['999999999999999999999999', '01'] as $badParent) {
            $resp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
                'name'      => 'TP_OVF',
                'type'      => 'TP',
                'parent_id' => $badParent,
            ]));
            $this->assertStringContainsString('Un groupe de TP doit être rattaché à un groupe de TD.', $resp->getContent());
        }

        // Espace insécable UTF-8 (U+00A0) non supprimé par trim() -> accepté comme nom valide
        $rNbsp = $ctrl->createGroup($this->postRequest('/admin/groups/create', [
            'name' => "\u{00A0}",
            'type' => 'TD',
        ]));
        $this->assertStringContainsString("Le groupe « \u{00A0} » a été créé en statut provisoire.", $rNbsp->getContent());

        // Tableaux POST sur name/type/status : cast (string) émet E_WARNING "Array to string conversion"
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            if ($errno === E_WARNING) {
                $warnings[] = $errstr;
                return true;
            }
            return false;
        });
        try {
            $rArrName = $ctrl->createGroup($this->postRequest('/admin/groups/create', ['name' => ['x'], 'type' => 'TD']));
            $rArrType = $ctrl->createGroup($this->postRequest('/admin/groups/create', ['name' => 'TD_Y', 'type' => ['TD']]));
            $rArrStatus = $ctrl->updateStatus($this->postRequest('/admin/groups/status', ['group_id' => '1', 'status' => ['final']]));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('Le groupe « Array » a été créé en statut provisoire.', $rArrName->getContent());
        $this->assertStringContainsString('Type de groupe invalide (TD ou TP attendu).', $rArrType->getContent());
        $this->assertStringContainsString('Données invalides.', $rArrStatus->getContent());

        // finalize_all sur table vide renvoie tout de même le message de succès
        $this->pdo->exec('DELETE FROM student_groups');
        $rEmptyAll = $ctrl->updateStatus($this->postRequest('/admin/groups/status', ['action' => 'finalize_all']));
        $this->assertStringContainsString('Tous les groupes provisoires sont passés en statut définitif.', $rEmptyAll->getContent());

        // group_id='+0' et '-0' sont acceptés comme 0 par filter_var() (retirent l'élève) ; '00' est rejeté
        $stuId = DatabaseTestHelper::insertUser($this->pdo, 'edge@etu.univ-amu.fr', 'edge_s', 'Pass1234', verified: true, role: 1);
        $rPlusZero = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $stuId, 'group_id' => '+0']));
        $this->assertStringContainsString('edge_s a été retiré de son groupe.', $rPlusZero->getContent());
        $rMinusZero = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $stuId, 'group_id' => '-0']));
        $this->assertStringContainsString('edge_s a été retiré de son groupe.', $rMinusZero->getContent());
        $rDoubleZero = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $stuId, 'group_id' => '00']));
        $this->assertStringContainsString('Données invalides.', $rDoubleZero->getContent());
    }

    public function testAssignStudentMoveUpdatesCountsInRenderedHtml(): void
    {
        $this->actAsAdmin();
        $ctrl = $this->makeController('/admin/groups/assign');
        $td1 = DatabaseTestHelper::insertGroup($this->pdo, 'TD1', 'TD');
        $td2 = DatabaseTestHelper::insertGroup($this->pdo, 'TD2', 'TD');
        $tp2a = DatabaseTestHelper::insertGroup($this->pdo, 'TP2A', 'TP', $td2);
        $stuId = DatabaseTestHelper::insertUser($this->pdo, 'mv@etu.univ-amu.fr', 'mover', 'Pass1234', verified: true, role: 1);

        $ctrl->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $stuId, 'group_id' => (string) $td1]));
        $this->assertSame(1, $this->groups->countMembers($td1));

        $rMove = $ctrl->assignStudent($this->postRequest('/admin/groups/assign', ['user_id' => (string) $stuId, 'group_id' => (string) $tp2a]));
        $html = $rMove->getContent();
        $this->assertSame(0, $this->groups->countMembers($td1));
        $this->assertSame(1, $this->groups->countMembers($td2));
        $this->assertSame(1, $this->groups->countMembers($tp2a));
        $this->assertStringContainsString('<option value="' . $tp2a . '" selected>TP2A (TP - TD2)</option>', $html);
    }
}
