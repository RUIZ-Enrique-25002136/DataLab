<?php

namespace App\Controller;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\User;
use App\Models\UserRepository;
use App\Core\Env;   

use DateTimeImmutable;

/**
 * Administration des rôles des membres, réservée aux administrateurs (role === 3).
 */
class AdminController
{
    private const PER_PAGE = 10;
    private const ALLOWED_ROLES = [1, 2, 3];
    private const INVITATION_TTL = '+7 days';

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
        if ($admin->role !== 3) {
            return Response::redirect('/');
        }

        $errors = [];
        $success = false;

        if ($request->isPost()) {
            $targetId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $newRole = filter_var($request->get('role'), FILTER_VALIDATE_INT);

            if (!Csrf::check()) {
                $errors[] = 'Session expirée, veuillez réessayer.';
            } elseif ($targetId === false || $newRole === false || !in_array($newRole, self::ALLOWED_ROLES, true)) {
                $errors[] = 'Données invalides.';
            } else {
                $targetUser = $this->users->findById($targetId);
                if ($targetUser === null) {
                    $errors[] = 'Utilisateur introuvable.';
                } elseif ($targetUser->id === $admin->id && $newRole !== 3) {
                    $errors[] = 'Vous ne pouvez pas retirer votre propre rôle administrateur.';
                } elseif ($this->users->updateRole($targetUser->id, $newRole)) {
                    $success = true;
                } else {
                    $errors[] = 'Une erreur est survenue.';
                }
            }
        }

        $total = $this->users->countMembers();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = filter_var($request->get('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = $page === false ? 1 : min($page, $pages);

        return $this->view->render('admin_role', [
            'members' => $this->users->findPage(self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'page'    => $page,
            'pages'   => $pages,
            'total'   => $total,
            'errors'  => $errors,
            'success' => $success,
            'title'   => 'Gestion des rôles',
            'noindex' => true,
        ]);
    }

        /**
     * Affiche et traite la création d'un compte invité par l'administrateur (GET et POST /admin/users/new).
     */
    public function createUser(Request $request): Response
    {
        $admin = $this->currentUser();
        if ($admin === null) {
            return Response::redirect('/login');
        }
        if ($admin->role !== 3) {
            return Response::redirect('/');
        }

        $errors = [];
        $success = '';
        $email = '';
        $selectedRole = 1;
        $allowedDomains = $this->allowedDomains();

        if ($request->isPost()) {
            $email = strtolower(trim((string) $request->get('email', '')));
            $role = filter_var($request->get('role', 1), FILTER_VALIDATE_INT);
            if ($role !== false && in_array($role, self::ALLOWED_ROLES, true)) {
                $selectedRole = $role;
            }

            if (!Csrf::check()) {
                $errors[] = 'Session expirée, veuillez réessayer.';
            } elseif (!User::isAllowedEmailDomain($email, $allowedDomains)) {
                $errors[] = 'Adresse email universitaire non autorisée.';
            } elseif ($role === false || !in_array($role, self::ALLOWED_ROLES, true)) {
                $errors[] = 'Rôle invalide.';
            } elseif ($this->users->emailExists($email)) {
                $errors[] = 'Un compte existe déjà avec cette adresse email.';
            } else {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = (new DateTimeImmutable(self::INVITATION_TTL))->format('Y-m-d H:i:s');

                if ($this->users->createInvited($email, $role, $tokenHash, $expiresAt)) {
                    $this->sendActivationEmail($email, $rawToken);
                    $success = 'Invitation envoyée à ' . $email . '.';
                    $email = '';
                    $selectedRole = 1;
                } else {
                    $errors[] = 'Une erreur est survenue lors de la création du compte.';
                }
            }
        }

        return $this->view->render('admin_create_user', [
            'errors'             => $errors,
            'success'            => $success,
            'email'              => $email,
            'selectedRole'       => $selectedRole,
            'allowedDomains'     => $allowedDomains,
            'pendingInvitations' => $this->users->findPendingInvitations(),
            'title'              => 'Créer un compte',
            'noindex'            => true,
        ]);
    }

    /**
     * Régénère et renvoie un lien d'activation pour un compte non encore activé (POST /admin/users/resend).
     */
    public function resendInvitation(Request $request): Response
    {
        $admin = $this->currentUser();
        if ($admin === null) {
            return Response::redirect('/login');
        }
        if ($admin->role !== 3) {
            return Response::redirect('/');
        }

        $errors = [];
        $success = '';
        $targetId = filter_var($request->get('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (!Csrf::check()) {
            $errors[] = 'Session expirée, veuillez réessayer.';
        } elseif ($targetId === false) {
            $errors[] = 'Utilisateur invalide.';
        } else {
            $targetUser = $this->users->findById($targetId);
            if ($targetUser === null || $targetUser->verified) {
                $errors[] = 'Aucune invitation en attente pour cet utilisateur.';
            } else {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = (new DateTimeImmutable(self::INVITATION_TTL))->format('Y-m-d H:i:s');

                if ($this->users->refreshActivationToken($targetUser->id, $tokenHash, $expiresAt)) {
                    $this->sendActivationEmail($targetUser->email, $rawToken);
                    $success = 'Nouveau lien d\'activation envoyé à ' . $targetUser->email . '.';
                } else {
                    $errors[] = 'Impossible de renvoyer l\'invitation.';
                }
            }
        }

        return $this->view->render('admin_create_user', [
            'errors'             => $errors,
            'success'            => $success,
            'email'              => '',
            'selectedRole'       => 1,
            'allowedDomains'     => $this->allowedDomains(),
            'pendingInvitations' => $this->users->findPendingInvitations(),
            'title'              => 'Créer un compte',
            'noindex'            => true,
        ]);
    }

    /**
     * Retourne la liste des domaines email autorisés depuis `.env`.
     *
     * @return string[]
     */
    private function allowedDomains(): array
    {
        $raw = Env::get('ALLOWED_EMAIL_DOMAINS') ?? 'univ-amu.fr,etu.univ-amu.fr';

        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $d): bool => $d !== ''));
    }

    /**
     * Envoie le lien d'activation permettant à l'utilisateur invité de définir son pseudo et son mot de passe.
     */
    private function sendActivationEmail(string $email, string $rawToken): void
    {
        $siteUrl = rtrim(Env::get('SITE_URL') ?? 'https://beghin.alwaysdata.net', '/');
        $link = $siteUrl . '/activate?token=' . urlencode($rawToken);
        $message = "Votre compte DataLab a été créé par un administrateur.\n\n"
            . "Activez votre compte en choisissant votre pseudo et votre mot de passe ici :\n"
            . $link;

        mail($email, 'Activation de votre compte DataLab', $message);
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
