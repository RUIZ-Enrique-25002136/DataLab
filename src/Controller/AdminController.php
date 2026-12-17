<?php

namespace App\Controller;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\User;
use App\Models\UserRepository;

/**
 * Administration des rôles des membres, réservée aux administrateurs.
 */
class AdminController
{
    private const PER_PAGE = 10;

    /**
     * @param UserRepository $users Accès aux comptes utilisateurs
     * @param View           $view  Moteur de templates
     */
    public function __construct(
        private UserRepository $users,
        private View $view,
    ) {}

    /**
     * Affiche et traite la modification du rôle des membres (GET et POST /adminRole).
     */
    public function adminRole(Request $request): Response
    {
        $admin = $this->currentUser();
        if ($admin === null) {
            return Response::redirect('/login');
        }
        if (!$admin->isAdmin()) {
            return Response::redirect('/');
        }

        $errors = [];
        $success = false;

        if ($request->isPost()) {
            [$success, $errors] = $this->handleRoleUpdate($request, $admin);
        }

        $page = filter_var($request->get('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $pagination = $this->users->paginateMembers($page === false ? 1 : $page, self::PER_PAGE);

        return $this->view->render('admin_role', $pagination + [
            'errors'  => $errors,
            'success' => $success,
            'title'   => 'Gestion des rôles',
            'noindex' => true,
        ]);
    }

    /**
     * Valide et applique une demande de changement de rôle.
     *
     * @return array{0: bool, 1: string[]}
     */
    private function handleRoleUpdate(Request $request, User $admin): array
    {
        if (!Csrf::check()) {
            return [false, ['Session expirée, veuillez réessayer.']];
        }

        $targetId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $newRole = filter_var($request->get('role'), FILTER_VALIDATE_INT);

        if ($targetId === false || $newRole === false || !array_key_exists($newRole, User::ROLES)) {
            return [false, ['Données invalides.']];
        }

        $targetUser = $this->users->findById($targetId);
        if ($targetUser === null) {
            return [false, ['Utilisateur introuvable.']];
        }
        if ($targetUser->id === $admin->id && $newRole !== User::ROLE_ADMIN) {
            return [false, ['Vous ne pouvez pas retirer votre propre rôle administrateur.']];
        }
        if (!$this->users->updateRole($targetUser->id, $newRole)) {
            return [false, ['Une erreur est survenue.']];
        }

        return [true, []];
    }

    /**
     * Retrouve en base l'utilisateur de la session, ou null si personne n'est connecté.
     */
    private function currentUser(): ?User
    {
        $id = $_SESSION['user']['id'] ?? null;

        return $id === null ? null : $this->users->findById((int) $id);
    }
}
