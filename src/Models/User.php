<?php
namespace App\Models;

/**
 * Utilisateur du site, tel qu'enregistré dans la table `users`.
 */
final class User
{
    public const ROLE_STUDENT = 1;
    public const ROLE_TEACHER = 2;
    public const ROLE_ADMIN   = 3;

    /** @var array<int, string> */
    public const ROLES = [
        self::ROLE_STUDENT => 'Élève',
        self::ROLE_TEACHER => 'Professeur',
        self::ROLE_ADMIN   => 'Admin',
    ];

    /**
     * @param int         $id                  Identifiant en base
     * @param string      $email               Adresse email, unique, qui sert d'identifiant de connexion
     * @param ?string     $passwordHash        Mot de passe haché avec password_hash() (null tant que le compte invité n'est pas activé)
     * @param bool        $verified            true si l'adresse email a été confirmée par le lien reçu
     * @param int         $role                Rôle du compte (1 = Élève, 2 = Professeur, 3 = Admin)
     * @param ?string     $login               Login affiché aux autres membres (null pour les anciens comptes ou comptes invités)
     * @param ?string     $createdAt           Date d'inscription (format SQL DATETIME)
     * @param ?string     $activationExpiresAt Date d'expiration du jeton d'activation (format SQL DATETIME, ou null)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly ?string $passwordHash,
        public readonly bool $verified,
        public readonly int $role = 1,
        public readonly ?string $login = null,
        public readonly ?string $createdAt = null,
        public readonly ?string $activationExpiresAt = null,
    ) {
    }

    /**
     * Indique si un login respecte le format : 3 à 30 caractères, lettres, chiffres, - ou _.
     *
     * @param string $login Login saisi dans un formulaire
     * @return bool true si le format est valide
     */
    public static function isValidLogin(string $login): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{3,30}$/', $login) === 1;
    }

    /**
     * Vérifie un mot de passe saisi par rapport au hash enregistré.
     *
     * @param string $password Mot de passe en clair saisi dans le formulaire
     * @return bool true si le mot de passe est correct
     */
    public function verifyPassword(string $password): bool
    {
        if ($this->passwordHash === null) {
            return false;
        }

        return password_verify($password, $this->passwordHash);
    }

    /**
     * Indique si le domaine d'une adresse email correspond exactement à l'un des domaines autorisés.
     *
     * @param string   $email          Adresse email à vérifier
     * @param string[] $allowedDomains Liste des domaines autorisés (correspondance exacte)
     * @return bool true si l'adresse est valide et son domaine est autorisé
     */
    public static function isAllowedEmailDomain(string $email, array $allowedDomains): bool
    {
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return false;
        }

        $domain = strtolower(substr($email, $atPos + 1));

        $normalized = [];
        foreach ($allowedDomains as $allowed) {
            $clean = strtolower(trim($allowed));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return in_array($domain, $normalized, true);
    }


    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }



    /**
     * Renvoie tous les rôles que ce rôle réel peut temporairement endosser
     * (lui-même et tous les rôles inférieurs).
     *
     * @return int[]
     */
    public static function allowedViewsFor(int $realRole): array
    {
        return match ($realRole) {
            self::ROLE_STUDENT => [self::ROLE_STUDENT],
            self::ROLE_TEACHER => [self::ROLE_STUDENT, self::ROLE_TEACHER],
            self::ROLE_ADMIN => [self::ROLE_STUDENT, self::ROLE_TEACHER, self::ROLE_ADMIN],
            default => [],
        };
    }

}
