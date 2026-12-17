<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SqlSchemaTest extends TestCase
{
    private string $schema;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/sql/schema.sql';
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertIsString($contents);
        $this->schema = $contents;
    }

    public function testSchemaUsesIdempotentCreateTableIfNotExists(): void
    {
        $this->assertMatchesRegularExpression('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+users\b/i', $this->schema);
    }

    public function testSchemaUsesInnodbAndUtf8mb4UnicodeCollation(): void
    {
        $this->assertStringContainsString('ENGINE=InnoDB', $this->schema);
        $this->assertStringContainsString('DEFAULT CHARSET=utf8mb4', $this->schema);
        $this->assertStringContainsString('COLLATE=utf8mb4_unicode_ci', $this->schema);
    }

    public function testSchemaDefinesAllExpectedUsersColumns(): void
    {
        $expectedPatterns = [
            'id'           => '/\bid\s+INT\s+UNSIGNED\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i',
            'email'        => '/\bemail\s+VARCHAR\(255\)\s+NOT\s+NULL\b/i',
            'login'        => '/\blogin\s+VARCHAR\(50\)\s+DEFAULT\s+NULL\b/i',
            'password'     => '/\bpassword\s+VARCHAR\(255\)\s+NOT\s+NULL\b/i',
            'role'         => '/\brole\s+TINYINT\s+DEFAULT\s+\'1\'\s+NOT\s+NULL\b/i',
            'created_at'   => '/\bcreated_at\s+DATETIME\s+DEFAULT\s+CURRENT_TIMESTAMP\b/i',
            'verified'     => '/\bverified\s+BOOL\s+DEFAULT\s+FALSE\b/i',
            'verify_token' => '/\bverify_token\s+VARCHAR\(64\)/i',
        ];

        foreach ($expectedPatterns as $column => $pattern) {
            $this->assertMatchesRegularExpression($pattern, $this->schema, "Colonne attendue manquante ou modifiée : {$column}");
        }
    }

    public function testSchemaDefinesUniqueConstraintsAndCreatedAtIndex(): void
    {
        $this->assertMatchesRegularExpression('/UNIQUE\s+KEY\s+uk_user_email\s*\(\s*email\s*\)/i', $this->schema);
        $this->assertMatchesRegularExpression('/UNIQUE\s+KEY\s+uk_user_login\s*\(\s*login\s*\)/i', $this->schema);
        $this->assertMatchesRegularExpression('/INDEX\s+idx_user_created\s*\(\s*created_at\s+DESC\s*\)/i', $this->schema);
    }

    public function testEnvExampleContainsAllRequiredApplicationKeys(): void
    {
        $path = dirname(__DIR__, 2) . '/.env.example';
        $this->assertFileExists($path);
        $parsed = parse_ini_file($path);
        $this->assertIsArray($parsed);

        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'SITE_URL'] as $key) {
            $this->assertArrayHasKey($key, $parsed, "Clé manquante dans .env.example : {$key}");
        }
    }

    public function testInitDbScriptChecksPdoMysqlAndReferencesSchemaSql(): void
    {
        $path = dirname(__DIR__, 2) . '/sql/init_db.php';
        $this->assertFileExists($path);
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $this->assertStringContainsString("extension_loaded('pdo_mysql')", $content);
        $this->assertStringContainsString('/schema.sql', $content);
    }
}
