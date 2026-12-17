<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Env;
use App\Core\View;
use PDO;
use PDOStatement;
use ReflectionClass;

/**
 * Sous-classe PDOStatement reproduisant le comportement bufferisé de MariaDB/MySQL
 * où rowCount() renvoie le nombre de lignes d'un SELECT (utilisé par UserRepository::tokenExists).
 */
class BufferedSelectStatement extends PDOStatement
{
    private ?int $selectRowCount = null;

    protected function __construct()
    {
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if ($ok && preg_match('/^\s*SELECT\b/i', $this->queryString) === 1) {
            $rows = $this->fetchAll(PDO::FETCH_ASSOC);
            $this->selectRowCount = count($rows);
            parent::execute($params);
        } else {
            $this->selectRowCount = null;
        }

        return $ok;
    }

    public function rowCount(): int
    {
        return $this->selectRowCount ?? parent::rowCount();
    }
}

/**
 * Fabrique de base SQLite en mémoire et utilitaires de réinitialisation d'état pour les tests.
 */
final class DatabaseTestHelper
{
    public static function createSqlitePdo(bool $bufferedSelect = true): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        if ($bufferedSelect) {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BufferedSelectStatement::class]);
        }

        $pdo->exec(<<<'SQL'
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email VARCHAR(255) NOT NULL UNIQUE,
                login VARCHAR(50) DEFAULT NULL UNIQUE,
                password VARCHAR(255) DEFAULT NULL,
                role INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                verified INTEGER NOT NULL DEFAULT 0,
                verify_token VARCHAR(64) DEFAULT NULL,
                activation_token VARCHAR(64) DEFAULT NULL,
                activation_expires_at DATETIME DEFAULT NULL
            );
            CREATE INDEX idx_user_activation_token ON users (activation_token);
        SQL);

        return $pdo;
    }

    /**
     * Base SQLite sans table `users` afin de déclencher des PDOException sur les requêtes.
     */
    public static function createBrokenPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }

    public static function insertUser(
        PDO $pdo,
        string $email,
        ?string $login,
        ?string $plainPassword,
        bool $verified = true,
        int $role = 1,
        ?string $verifyToken = null,
        ?string $createdAt = '2026-01-15 10:00:00',
        ?string $activationToken = null,
        ?string $activationExpiresAt = null,
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO users (email, login, password, role, created_at, verified, verify_token, activation_token, activation_expires_at)
             VALUES (:email, :login, :password, :role, :created_at, :verified, :verify_token, :activation_token, :activation_expires_at)'
        );
        $stmt->execute([
            'email'                 => $email,
            'login'                 => $login,
            'password'              => $plainPassword !== null ? password_hash($plainPassword, PASSWORD_DEFAULT) : null,
            'role'                  => $role,
            'created_at'            => $createdAt,
            'verified'              => $verified ? 1 : 0,
            'verify_token'          => $verifyToken,
            'activation_token'      => $activationToken,
            'activation_expires_at' => $activationExpiresAt,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $shared
     */
    public static function createView(array $shared = []): View
    {
        $defaults = [
            'user'        => $_SESSION['user'] ?? null,
            'currentPath' => '/',
        ];

        return new View(dirname(__DIR__, 2) . '/src/views', $shared + $defaults);
    }

    public static function resetGlobals(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_SERVER = [];
        MailSpy::reset();
        SessionSpy::reset();
        self::resetEnv();
    }

    public static function resetEnv(): void
    {
        $ref = new ReflectionClass(Env::class);
        $prop = $ref->getProperty('config');
        $prop->setValue(null, null);
    }

    public static function loadEnv(string $content): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'datalab_env_');
        if ($envFile === false) {
            throw new \RuntimeException('Unable to create temporary env file.');
        }

        try {
            file_put_contents($envFile, $content);
            Env::charger($envFile);
        } finally {
            @unlink($envFile);
        }
    }
}
