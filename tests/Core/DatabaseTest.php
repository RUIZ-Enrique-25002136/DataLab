<?php

declare(strict_types=1);

use App\Core\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    public function testDatabaseIsAFinalSingletonWithPrivateConstructorAndClone(): void
    {
        $ref = new ReflectionClass(Database::class);

        $this->assertTrue($ref->isFinal());
        $this->assertTrue($ref->getConstructor()?->isPrivate());
        $this->assertTrue($ref->getMethod('__clone')->isPrivate());
        $this->assertTrue($ref->getMethod('connexion')->isStatic());
        $this->assertTrue($ref->getMethod('connexion')->isPublic());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function missingKeyProvider(): array
    {
        return [
            'missing DB_HOST' => ["DB_NAME=sae_s3\nDB_USER=root\nDB_PASS=secret\n", 'DB_HOST'],
            'missing DB_NAME' => ["DB_HOST=127.0.0.1\nDB_USER=root\nDB_PASS=secret\n", 'DB_NAME'],
            'missing DB_USER' => ["DB_HOST=127.0.0.1\nDB_NAME=sae_s3\nDB_PASS=secret\n", 'DB_USER'],
            'missing DB_PASS' => ["DB_HOST=127.0.0.1\nDB_NAME=sae_s3\nDB_USER=root\n", 'DB_PASS'],
        ];
    }

    #[DataProvider('missingKeyProvider')]
    public function testConnexionFailsCleanlyWhenRequiredEnvKeyIsMissing(string $envContent, string $missingKey): void
    {
        $envFile = tempnam(sys_get_temp_dir(), 'datalab_db_env_');
        $this->assertIsString($envFile);
        file_put_contents($envFile, $envContent);

        try {
            $autoload = dirname(__DIR__, 2) . '/autoload.php';
            $code = sprintf(
                'require %s; App\Core\Env::charger(%s); App\Core\Database::connexion();',
                var_export($autoload, true),
                var_export($envFile, true)
            );
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output);
            $joined = implode("\n", $output);

            $this->assertStringContainsString("clé {$missingKey} absente du fichier .env.", $joined);
        } finally {
            unlink($envFile);
        }
    }

    public function testConnexionHidesCredentialsWhenDatabaseIsUnreachable(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql extension not loaded.');
        }

        $envFile = tempnam(sys_get_temp_dir(), 'datalab_db_env_');
        $this->assertIsString($envFile);
        file_put_contents(
            $envFile,
            "DB_HOST=127.0.0.1\nDB_PORT=1\nDB_NAME=nonexistent_db\nDB_USER=secret_user\nDB_PASS=super_secret_pwd_123\n"
        );

        try {
            $autoload = dirname(__DIR__, 2) . '/autoload.php';
            $code = sprintf(
                'require %s; App\Core\Env::charger(%s); App\Core\Database::connexion();',
                var_export($autoload, true),
                var_export($envFile, true)
            );
            // Redirect stderr away from stdout so we inspect only HTTP body output
            $stdout = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null', $stdout);
            $body = implode("\n", $stdout);

            $this->assertStringContainsString('Service momentanément indisponible.', $body);
            $this->assertStringNotContainsString('super_secret_pwd_123', $body);
            $this->assertStringNotContainsString('secret_user', $body);
        } finally {
            unlink($envFile);
        }
    }

    public function testConnexionReturnsCachedSingletonInstanceWithoutReadingEnv(): void
    {
        $ref = new ReflectionClass(Database::class);
        $prop = $ref->getProperty('instance');
        $previous = $prop->getValue();
        $sqlite = new PDO('sqlite::memory:');

        try {
            $prop->setValue(null, $sqlite);
            $this->assertSame($sqlite, Database::connexion());
        } finally {
            $prop->setValue(null, $previous);
        }
    }

    public function testConnexionDoesNotRequireOptionalDbPortKey(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql extension not loaded.');
        }

        $envFile = tempnam(sys_get_temp_dir(), 'datalab_db_port_');
        $this->assertIsString($envFile);
        // Utilise un nom d'hôte invalide sans DB_PORT pour vérifier que le port par défaut (3306) est accepté
        file_put_contents(
            $envFile,
            "DB_HOST=127.0.0.1\nDB_NAME=nonexistent_db\nDB_USER=u\nDB_PASS=p\n"
        );

        try {
            $autoload = dirname(__DIR__, 2) . '/autoload.php';
            $code = sprintf(
                'require %s; App\Core\Env::charger(%s); App\Core\Database::connexion();',
                var_export($autoload, true),
                var_export($envFile, true)
            );
            $stdout = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null', $stdout);
            $body = implode("\n", $stdout);

            $this->assertStringNotContainsString('clé DB_PORT absente', $body);
        } finally {
            unlink($envFile);
        }
    }
}
