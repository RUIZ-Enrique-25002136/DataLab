<?php

namespace App\Controller;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\GroupRepository;
use App\Models\PromotionRepository;
use App\Models\StudentGroup;
use App\Models\User;
use App\Models\UserRepository;
use PDOException;

/**
 * Gestion des groupes TD/TP (provisoires et définitifs) et affectation des élèves.
 * Réservé aux administrateurs.
 */
class AdminGroupController
{
    private const ALLOWED_TYPES = ['TD', 'TP'];
    private const ALLOWED_STATUSES = ['provisional', 'final'];

    public function __construct(
        private UserRepository $users,
        private GroupRepository $groups,
        private PromotionRepository $promotions,
        private View $view,
    ) {}

    /**
     * Affiche la page de gestion des groupes et des élèves (GET /admin/groups).
     */
    public function index(Request $request): Response
    {
        $auth = $this->requireAdmin();
        if ($auth instanceof Response) {
            return $auth;
        }

        return $this->renderPage();
    }

    /**
     * Crée un groupe de TD ou de TP (rattaché à un TD) (POST /admin/groups/create).
     */
    public function createGroup(Request $request): Response
    {
        $auth = $this->requireAdmin();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage(['Session expirée, veuillez réessayer.']);
        }

        $name = trim((string) $request->get('name', ''));
        $type = (string) $request->get('type', '');

        if ($name === '' || mb_strlen($name) > 50) {
            return $this->renderPage(['Le nom du groupe doit contenir entre 1 et 50 caractères.']);
        }
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return $this->renderPage(['Type de groupe invalide (TD ou TP attendu).']);
        }

        $parentId = null;
        $promotionId = null;
        $track = null;

        if ($type === 'TP') {
            $parsedParent = filter_var($request->get('parent_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedParent === false) {
                return $this->renderPage(['Un groupe de TP doit être rattaché à un groupe de TD.']);
            }
            $parent = $this->groups->findById($parsedParent);
            if ($parent === null || $parent->type !== 'TD') {
                return $this->renderPage(['Le groupe de TD parent sélectionné est introuvable.']);
            }
            $parentId = $parent->id;
            $promotionId = $parent->promotionId;
            $track = $parent->track;
        } else {
            $parsedPromo = filter_var($request->get('promotion_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedPromo === false) {
                return $this->renderPage(['Veuillez sélectionner une promotion.']);
            }
            $promotion = $this->promotions->findById($parsedPromo);
            if ($promotion === null) {
                return $this->renderPage(['Promotion introuvable.']);
            }
            $promotionId = $promotion->id;

            $rawTrack = trim((string) $request->get('track', ''));
            if ($promotion->year === 1) {
                $track = null;
            } else {
                if (!array_key_exists($rawTrack, StudentGroup::TRACKS)) {
                    return $this->renderPage(['À partir de la 2ème année, vous devez choisir Groupe A (Crypto) ou Groupe B (Dev).']);
                }
                $track = $rawTrack;
            }
        }

        try {
            if ($this->groups->create($promotionId, $name, $type, $track, $parentId) === null) {
                return $this->renderPage(['Un groupe avec ce nom existe déjà dans cette promotion.']);
            }
        } catch (PDOException) {
            return $this->renderPage(['Une erreur technique est survenue lors de la création du groupe.']);
        }

        return $this->renderPage([], "Le groupe « {$name} » a été créé en statut provisoire.");
    }

    /**
     * Supprime un groupe (POST /admin/groups/delete).
     */
    public function deleteGroup(Request $request): Response
    {
        $auth = $this->requireAdmin();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage(['Session expirée, veuillez réessayer.']);
        }

        $groupId = filter_var($request->get('group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($groupId === false || !$this->groups->delete($groupId)) {
            return $this->renderPage(['Groupe introuvable ou impossible à supprimer.']);
        }

        return $this->renderPage([], 'Le groupe a été supprimé.');
    }

    /**
     * Assigne, déplace ou retire un élève d'un groupe (POST /admin/groups/assign).
     */
    public function assignStudent(Request $request): Response
    {
        $auth = $this->requireAdmin();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage(['Session expirée, veuillez réessayer.']);
        }

        $userId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $groupId = filter_var($request->get('group_id', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($userId === false || $groupId === false) {
            return $this->renderPage(['Données invalides.']);
        }

        $student = $this->users->findById($userId);
        if ($student === null || $student->role !== User::ROLE_STUDENT) {
            return $this->renderPage(['Élève introuvable.']);
        }

        if ($groupId === 0) {
            $this->groups->removeStudent($student->id);
            return $this->renderPage([], "{$student->displayName()} a été retiré de son groupe.");
        }

        if (!$this->groups->assignStudent($student->id, $groupId)) {
            return $this->renderPage(['Impossible d’assigner cet élève (groupe introuvable).']);
        }

        return $this->renderPage([], "Le groupe de {$student->displayName()} a été mis à jour.");
    }

    /**
     * Bascule le statut d'un groupe (provisoire <-> définitif) ou finalise tous les groupes (POST /admin/groups/status).
     */
    public function updateStatus(Request $request): Response
    {
        $auth = $this->requireAdmin();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage(['Session expirée, veuillez réessayer.']);
        }

        if ($request->get('action') === 'finalize_all') {
            $this->groups->finalizeAll();
            return $this->renderPage([], 'Tous les groupes provisoires sont passés en statut définitif.');
        }

        $groupId = filter_var($request->get('group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = (string) $request->get('status', '');

        if ($groupId === false || !in_array($status, self::ALLOWED_STATUSES, true)) {
            return $this->renderPage(['Données invalides.']);
        }

        if (!$this->groups->updateStatus($groupId, $status)) {
            return $this->renderPage(['Impossible de mettre à jour le statut du groupe.']);
        }

        return $this->renderPage([], 'Le statut du groupe a été mis à jour.');
    }

    /**
     * Charge toutes les données et rend la vue `admin_groups`.
     *
     * @param string[] $errors
     */
    private function renderPage(array $errors = [], ?string $success = null): Response
    {
        $groups = $this->groups->findAll();
        $memberCounts = [];
        foreach ($groups as $group) {
            $memberCounts[$group->id] = $this->groups->countMembers($group->id);
        }

        return $this->view->render('admin_groups', [
            'groups'          => $groups,
            'tdGroups'        => $this->groups->findByType('TD'),
            'promotions'      => $this->promotions->findAll(),
            'memberCounts'    => $memberCounts,
            'students'        => $this->users->findAllStudents(),
            'studentGroupMap' => $this->groups->findStudentGroupMap(),
            'errors'          => $errors,
            'success'         => $success,
            'title'           => 'Gestion des groupes',
            'noindex'         => true,
        ]);
    }

    private function requireAdmin(): User|Response
    {
        $id = $_SESSION['user']['id'] ?? null;
        $user = $id === null ? null : $this->users->findById((int) $id);

        if ($user === null) {
            return Response::redirect('/login');
        }
        if (!$user->isAdmin()) {
            return Response::redirect('/');
        }

        return $user;
    }
}