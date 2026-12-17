<?php

namespace App\Controller;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\GroupRepository;
use App\Models\PromotionRepository;
use App\Models\TeachingSessionRepository;
use App\Models\User;
use App\Models\UserRepository;

/**
 * Gestion des séances de TD/TP et assignation des groupes par les professeurs (et admins).
 */
class ProfessorController
{
    private const ALLOWED_TYPES = ['TD', 'TP'];

    public function __construct(
        private UserRepository $users,
        private GroupRepository $groups,
        private TeachingSessionRepository $sessions,
        private PromotionRepository $promotions,
        private View $view,
    ) {}

    /**
     * Affiche les séances TD/TP et les groupes assignés (GET /professor/sessions).
     */
    public function index(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }

        return $this->renderPage($auth);
    }

    /**
     * Crée une séance de TD ou de TP (POST /professor/sessions/create).
     */
    public function createSession(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage($auth, ['Session expirée, veuillez réessayer.']);
        }

        $title = trim((string) $request->get('title', ''));
        $type = (string) $request->get('type', '');

        if ($title === '' || mb_strlen($title) > 120) {
            return $this->renderPage($auth, ['Le titre doit contenir entre 1 et 120 caractères.']);
        }
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return $this->renderPage($auth, ['Type invalide (TD ou TP attendu).']);
        }

        $this->sessions->create($title, $type, $auth->id);

        return $this->renderPage($auth, [], "La séance « {$title} » ({$type}) a été créée.");
    }

    /**
     * Assigne un ou plusieurs groupes TD/TP à une séance (POST /professor/sessions/assign).
     */
    public function assignGroups(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage($auth, ['Session expirée, veuillez réessayer.']);
        }

        $sessionId = filter_var($request->get('session_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sessionId === false) {
            return $this->renderPage($auth, ['Séance invalide.']);
        }

        $session = $this->sessions->findById($sessionId);
        if ($session === null || ($session->professorId !== $auth->id && !$auth->isAdmin())) {
            return $this->renderPage($auth, ['Séance introuvable ou accès refusé.']);
        }

        $rawGroupIds = $request->get('group_ids', []);
        if (!is_array($rawGroupIds)) {
            $rawGroupIds = [];
        }

        $validGroupIds = [];
        foreach ($rawGroupIds as $rawId) {
            $gid = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($gid !== false && $this->groups->findById($gid) !== null) {
                $validGroupIds[] = $gid;
            }
        }

        if (!$this->sessions->setGroups($session->id, $validGroupIds)) {
            return $this->renderPage($auth, ['Erreur lors de l’enregistrement des groupes.']);
        }

        return $this->renderPage($auth, [], "Les groupes de « {$session->title} » ont été mis à jour.");
    }

    /**
     * Supprime une séance appartenant au professeur (POST /professor/sessions/delete).
     */
    public function deleteSession(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage($auth, ['Session expirée, veuillez réessayer.']);
        }

        $sessionId = filter_var($request->get('session_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sessionId === false) {
            return $this->renderPage($auth, ['Séance invalide.']);
        }

        $session = $this->sessions->findById($sessionId);
        if ($session === null || ($session->professorId !== $auth->id && !$auth->isAdmin())) {
            return $this->renderPage($auth, ['Séance introuvable ou accès refusé.']);
        }

        $this->sessions->delete($session->id);

        return $this->renderPage($auth, [], 'La séance a été supprimée.');
    }

    /**
     * Ajoute un élève à un groupe TD/TP lié aux séances du professeur (POST /professor/groups/add-student).
     */
    public function addStudent(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage($auth, ['Session expirée, veuillez réessayer.']);
        }

        $groupId = filter_var($request->get('group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($groupId === false || $userId === false) {
            return $this->renderPage($auth, ['Données invalides.']);
        }

        $group = $this->groups->findById($groupId);
        if ($group === null || !$this->canManageGroup($auth, $group->id)) {
            return $this->renderPage($auth, ['Groupe introuvable ou accès refusé.']);
        }

        $student = $this->users->findById($userId);
        if ($student === null || $student->role !== User::ROLE_STUDENT) {
            return $this->renderPage($auth, ['Élève introuvable.']);
        }

        if (!$this->groups->assignStudent($student->id, $group->id)) {
            return $this->renderPage($auth, ['Impossible d’ajouter cet élève au groupe.']);
        }

        return $this->renderPage($auth, [], "{$student->displayName()} a été ajouté au groupe « {$group->name} ».");
    }

    /**
     * Retire un élève d'un groupe TD/TP lié aux séances du professeur (POST /professor/groups/remove-student).
     */
    public function removeStudent(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }
        if (!Csrf::check()) {
            return $this->renderPage($auth, ['Session expirée, veuillez réessayer.']);
        }

        $groupId = filter_var($request->get('group_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($groupId === false || $userId === false) {
            return $this->renderPage($auth, ['Données invalides.']);
        }

        $group = $this->groups->findById($groupId);
        if ($group === null || !$this->canManageGroup($auth, $group->id)) {
            return $this->renderPage($auth, ['Groupe introuvable ou accès refusé.']);
        }

        $student = $this->users->findById($userId);
        if ($student === null || $student->role !== User::ROLE_STUDENT) {
            return $this->renderPage($auth, ['Élève introuvable.']);
        }

        $this->groups->removeStudentFromGroup($student->id, $group->id);

        return $this->renderPage($auth, [], "{$student->displayName()} a été retiré du groupe « {$group->name} ».");
    }

    /**
     * Charge les séances, les groupes et les affectations puis rend `professor_sessions`.
     *
     * @param string[] $errors
     */
    private function renderPage(User $user, array $errors = [], ?string $success = null): Response
    {
        $sessions = $user->isAdmin()
            ? $this->sessions->findAll()
            : $this->sessions->findByProfessor($user->id);

        $assignedGroups = [];
        foreach ($sessions as $session) {
            $assignedGroups[$session->id] = $this->sessions->findAssignedGroupIds($session->id);
        }

        $allGroups = $this->groups->findAll();
        if ($user->isAdmin()) {
            $managedGroups = $allGroups;
        } else {
            $allowedGroupIds = $this->sessions->findGroupIdsForProfessor($user->id);
            $managedGroups = array_values(array_filter(
                $allGroups,
                fn($group) => in_array($group->id, $allowedGroupIds, true)
            ));
        }

        $groupMembers = [];
        foreach ($managedGroups as $group) {
            $groupMembers[$group->id] = $this->groups->findMembers($group->id);
        }

        return $this->view->render('professor_sessions', [
            'sessions'       => $sessions,
            'groups'         => $allGroups,
            'promotions'     => $this->promotions->findAll(),
            'assignedGroups' => $assignedGroups,
            'managedGroups'  => $managedGroups,
            'groupMembers'   => $groupMembers,
            'students'       => $this->users->findAllStudents(),
            'errors'         => $errors,
            'success'        => $success,
            'title'          => 'Mes séances TD / TP',
            'noindex'        => true,
        ]);
    }

    private function canManageGroup(User $user, int $groupId): bool
    {
        return $user->isAdmin()
            || in_array($groupId, $this->sessions->findGroupIdsForProfessor($user->id), true);
    }

    private function requireProfessor(): User|Response
    {
        $id = $_SESSION['user']['id'] ?? null;
        $user = $id === null ? null : $this->users->findById((int) $id);

        if ($user === null) {
            return Response::redirect('/login');
        }
        if ($user->role !== User::ROLE_TEACHER && !$user->isAdmin()) {
            return Response::redirect('/');
        }

        return $user;
    }
}
