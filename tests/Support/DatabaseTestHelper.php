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
                password VARCHAR(255) NOT NULL,
                role INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                verified INTEGER NOT NULL DEFAULT 0,
                verify_token VARCHAR(64) DEFAULT NULL
            )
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
        string $plainPassword,
        bool $verified = true,
        int $role = 1,
        ?string $verifyToken = null,
        ?string $createdAt = '2026-01-15 10:00:00',
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO users (email, login, password, role, created_at, verified, verify_token)
             VALUES (:email, :login, :password, :role, :created_at, :verified, :verify_token)'
        );
        $stmt->execute([
            'email'        => $email,
            'login'        => $login,
            'password'     => password_hash($plainPassword, PASSWORD_DEFAULT),
            'role'         => $role,
            'created_at'   => $createdAt,
            'verified'     => $verified ? 1 : 0,
            'verify_token' => $verifyToken,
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
}
