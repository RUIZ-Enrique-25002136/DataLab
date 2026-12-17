<?php
namespace App\Models;
use PDO;
use PDOException;

/**
 * Accès à la table `users` : toutes les requêtes SQL sur les utilisateurs passent par cette classe.
 */
final class UserRepository
{
    /**
     * @param PDO $pdo Connexion à la base, obtenue avec connection()
     */
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Cherche un utilisateur par son adresse email.
     *
     * @param string $email Adresse email recherchée
     * @return User|null L'utilisateur trouvé, ou null s'il n'existe pas
     */
    public function findByEmail(string $email): ?User  {
        $query = $this->pdo->prepare('SELECT * FROM `users` WHERE `email` = :email LIMIT 1');
        $query->execute(['email' => $email]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row){
            return null;
        }
        return $this->hydrate($row);
    }  // null si absent

    /**
     * Cherche un utilisateur par son identifiant.
     *
     * @param int $id Identifiant du compte
     * @return User|null L'utilisateur trouvé, ou null s'il n'existe pas
     */
    public function findById(int $id): ?User
    {
        $query = $this->pdo->prepare('SELECT * FROM `users` WHERE `id` = :id LIMIT 1');
        $query->execute(['id' => $id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return $this->hydrate($row);
    }

    /**
     * Renvoie tous les élèves vérifiés, triés par login puis par email.
     *
     * @return User[]
     */
    public function findAllStudents(): array
    {
        $query = $this->pdo->query(
            'SELECT * FROM `users` WHERE `role` = 1 AND `verified` = TRUE ORDER BY `login`, `email`'
        );

        return array_map(
            fn(array $row) => $this->hydrate($row),
            $query->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Renvoie une page de la liste des membres vérifiés, du plus récent au plus ancien.
     *
     * @param int $limit  Nombre de membres par page
     * @param int $offset Nombre de membres à sauter (pages précédentes)
     * @return User[]
     */
    public function findPage(int $limit, int $offset): array
    {
        $query = $this->pdo->prepare('SELECT * FROM `users` WHERE `verified` = TRUE ORDER BY `created_at` DESC, `id` DESC LIMIT :limit OFFSET :offset');
        $query->bindValue('limit', $limit, PDO::PARAM_INT);
        $query->bindValue('offset', $offset, PDO::PARAM_INT);
        $query->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $query->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Compte les membres vérifiés, pour calculer le nombre de pages.
     *
     * @return int Nombre de membres vérifiés
     */
    public function countMembers(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM `users` WHERE `verified` = TRUE')->fetchColumn();
    }

    /**
     * Renvoie une page de membres vérifiés avec les métadonnées de pagination.
     *
     * @return array{members: User[], page: int, pages: int, total: int}
     */
    public function paginateMembers(int $page, int $perPage = 10): array
    {
        $total = $this->countMembers();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));

        return [
            'members' => $this->findPage($perPage, ($page - 1) * $perPage),
            'page'    => $page,
            'pages'   => $pages,
            'total'   => $total,
        ];
    }

    /**
     * Remplace le login d'un compte.
     *
     * @param int    $id    Identifiant du compte
     * @param string $login Nouveau login, déjà validé
     * @return bool true si le login a été enregistré
     */
    public function updateLogin(int $id, string $login): bool
    {
        $query = $this->pdo->prepare('UPDATE `users` SET `login` = :login WHERE `id` = :id');
        try {
            return $query->execute(['login' => $login, 'id' => $id]);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Modifie le rôle d'un compte (1 = Élève, 2 = Professeur, 3 = Admin).
     *
     * @param int $id   Identifiant du compte
     * @param int $role Nouveau rôle (1, 2 ou 3)
     * @return bool true si le rôle a été enregistré
     */
    public function updateRole(int $id, int $role): bool
    {
        $query = $this->pdo->prepare('UPDATE `users` SET `role` = :role WHERE `id` = :id');
        try {
            return $query->execute(['role' => $role, 'id' => $id]);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Remplace le mot de passe d'un compte par son identifiant.
     *
     * @param int    $id            Identifiant du compte
     * @param string $plainPassword Nouveau mot de passe en clair, haché avant l'enregistrement
     * @return bool true si le mot de passe a été modifié
     */
    public function updatePassword(int $id, string $plainPassword): bool
    {
        $query = $this->pdo->prepare('UPDATE `users` SET `password` = :password WHERE `id` = :id');
        try {
            return $query->execute([
                'password' => password_hash($plainPassword, PASSWORD_DEFAULT),
                'id'       => $id,
            ]);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Supprime définitivement un compte.
     *
     * @param int $id Identifiant du compte
     * @return bool true si un compte a été supprimé
     */
    public function delete(int $id): bool
    {
        $query = $this->pdo->prepare('DELETE FROM `users` WHERE `id` = :id');
        $query->execute(['id' => $id]);
        return $query->rowCount() > 0;
    }
    /**
     * Indique si une adresse email est déjà utilisée par un compte.
     *
     * @param string $email Adresse email à tester
     * @return bool true si un compte utilise déjà cette adresse
     */
    public function emailExists(string $email): bool {
        $query = $this->pdo->prepare('SELECT 1 FROM `users` WHERE `email` = :email LIMIT 1');
        $query->execute(['email' => $email]);
        return $query->fetchColumn() !== false;
    }
    /**
     * Indique si un login est déjà utilisé par un compte.
     *
     * @param string $login Login à tester
     * @return bool true si un compte utilise déjà ce login
     */
    public function loginExists(string $login): bool {
        $query = $this->pdo->prepare('SELECT 1 FROM `users` WHERE `login` = :login LIMIT 1');
        $query->execute(['login' => $login]);
        return $query->fetchColumn() !== false;
    }
    /**
     * Crée un compte non vérifié avec son jeton de vérification d'email.
     *
     * @param string $email         Adresse email du compte
     * @param string $login         Login affiché aux autres membres
     * @param string $plainPassword Mot de passe en clair, haché avant l'enregistrement
     * @param string $token         Jeton envoyé par mail pour confirmer l'adresse
     * @return bool true si le compte a été créé
     */
    public  function create(string $email, string $login, string $plainPassword,string $token): bool {
        $passwordHash = password_hash($plainPassword, PASSWORD_DEFAULT);
        $query = $this->pdo->prepare('INSERT INTO `users` (`email`, `login`, `password`,`verify_token`) VALUES (:email, :login, :password ,:token)');
        try{
           return $query->execute(['email' => $email, 'login' => $login, 'password' => $passwordHash, 'token' => $token]);
        }
        catch(PDOException $e){
            return false;
        }

    }

    /**
     * Crée un compte invité en attente d'activation (sans login ni mot de passe).
     *
     * @param string $email     Adresse email de l'utilisateur invité
     * @param int    $role      Rôle attribué (1 = Élève, 2 = Professeur, 3 = Admin)
     * @param string $tokenHash Empreinte SHA-256 du jeton d'activation
     * @param string $expiresAt Date d'expiration du jeton (format SQL DATETIME)
     * @return bool true si le compte invité a été créé
     */
    public function createInvited(string $email, int $role, string $tokenHash, string $expiresAt): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO users (email, login, password, role, verified, activation_token, activation_expires_at) VALUES (:email, NULL, NULL, :role, FALSE, :token, :expiresAt)'
            );
            return $stmt->execute([
                'email'     => $email,
                'role'      => $role,
                'token'     => $tokenHash,
                'expiresAt' => $expiresAt,
            ]);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Cherche un compte non vérifié correspondant à un jeton d'activation encore valide.
     *
     * @param string $tokenHash Empreinte SHA-256 du jeton d'activation
     * @return User|null L'utilisateur trouvé, ou null si le jeton est invalide ou expiré
     */
    public function findByActivationToken(string $tokenHash): ?User
    {
        if ($tokenHash === '') {
            return null;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'SELECT * FROM users WHERE activation_token = :token AND verified = FALSE AND activation_expires_at IS NOT NULL AND activation_expires_at > :now LIMIT 1'
        );
        $stmt->execute(['token' => $tokenHash, 'now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * Active un compte invité en définissant son login et son mot de passe, puis invalide le jeton.
     *
     * @param string $tokenHash     Empreinte SHA-256 du jeton d'activation
     * @param string $login         Login choisi par l'utilisateur
     * @param string $plainPassword Mot de passe en clair, haché avant l'enregistrement
     * @return bool true si le compte a été activé
     */
    public function activateAccount(string $tokenHash, string $login, string $plainPassword): bool
    {
        if ($tokenHash === '') {
            return false;
        }

        $passwordHash = password_hash($plainPassword, PASSWORD_DEFAULT);

        try {
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $stmt = $this->pdo->prepare(
                'UPDATE users SET login = :login, password = :password, verified = TRUE, activation_token = NULL, activation_expires_at = NULL WHERE activation_token = :token AND verified = FALSE AND activation_expires_at IS NOT NULL AND activation_expires_at > :now'
            );
            $stmt->execute([
                'login'    => $login,
                'password' => $passwordHash,
                'token'    => $tokenHash,
                'now'      => $now,
            ]);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Renvoie la liste des invitations en attente d'activation, de la plus récente à la plus ancienne.
     *
     * @return User[]
     */
    public function findPendingInvitations(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM users WHERE verified = FALSE AND activation_token IS NOT NULL ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute();

        return array_map(fn(array $row): User => $this->hydrate($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Renouvelle le jeton d'activation et sa date d'expiration pour un compte non vérifié.
     *
     * @param int    $id        Identifiant du compte invité
     * @param string $tokenHash Nouvelle empreinte SHA-256 du jeton d'activation
     * @param string $expiresAt Nouvelle date d'expiration (format SQL DATETIME)
     * @return bool true si le jeton a été mis à jour
     */
    public function refreshActivationToken(int $id, string $tokenHash, string $expiresAt): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE users SET activation_token = :token, activation_expires_at = :expiresAt WHERE id = :id AND verified = FALSE'
            );
            $stmt->execute([
                'token'     => $tokenHash,
                'expiresAt' => $expiresAt,
                'id'        => $id,
            ]);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Transforme une ligne de la table `users` en objet User.
     *
     * @param array<string, mixed> $row Ligne renvoyée par PDO
     * @return User
     */
    private function hydrate(array $row): User
    {
        return new User(
            (int) $row['id'],
            (string) $row['email'],
            isset($row['password']) ? (string) $row['password'] : null,
            (bool) $row['verified'],
            (int) ($row['role'] ?? 1),
            isset($row['login']) ? (string) $row['login'] : null,
            isset($row['created_at']) ? (string) $row['created_at'] : null,
            isset($row['activation_expires_at']) ? (string) $row['activation_expires_at'] : null,
        );
    }     // une ligne SQL -> un objet, en un seul endroit

    /**
     * Enregistre un jeton de réinitialisation du mot de passe pour un compte.
     *
     * @param string $email Adresse email du compte
     * @param string $token Jeton aléatoire de 64 caractères hexadécimaux
     * @return bool true si un compte correspond à cette adresse
     */
    public function setToken(string $email, string $token): bool
    {
        $stmt = $this->pdo->prepare("UPDATE users SET verify_token = ? WHERE email = ? AND verified = TRUE");
        $stmt->execute([$token, $email]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Indique si un jeton correspond à un compte.
     *
     * @param string $token Jeton reçu dans le lien
     * @return bool true si le jeton est valide
     */
    public function tokenExists(string $token): bool
    {
        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE verify_token = ?");
        $stmt->execute([$token]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Remplace le mot de passe du compte lié au jeton, puis invalide le jeton.
     *
     * @param string $token    Jeton reçu dans le lien de réinitialisation
     * @param string $password Nouveau mot de passe en clair, haché avant l'enregistrement
     * @return bool true si le mot de passe a été changé
     */
    public function resetPassword(string $token, string $password): bool
    {
        $stmt = $this->pdo->prepare("UPDATE users SET password = ?, verify_token = NULL WHERE verify_token = ?");
        $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $token]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Marque comme vérifié le compte lié au jeton, puis invalide le jeton.
     *
     * @param string $token Jeton reçu dans le lien de confirmation
     * @return bool true si un compte a été vérifié
     */
    public function verifyEmail(string $token): bool
    {
        $stmt = $this->pdo->prepare("UPDATE users SET verified = TRUE, verify_token = NULL WHERE verify_token = ?");
        $stmt->execute([$token]);
        return $stmt->rowCount() > 0;
    }
}