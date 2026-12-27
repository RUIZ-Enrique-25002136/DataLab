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
            'password'              => '/\bpassword\s+VARCHAR\(255\)\s+DEFAULT\s+NULL\b/i',
            'role'                  => '/\brole\s+TINYINT\s+DEFAULT\s+\'1\'\s+NOT\s+NULL\b/i',
            'created_at'            => '/\bcreated_at\s+DATETIME\s+DEFAULT\s+CURRENT_TIMESTAMP\b/i',
            'verified'              => '/\bverified\s+BOOL\s+DEFAULT\s+FALSE\b/i',
            'verify_token'          => '/\bverify_token\s+VARCHAR\(64\)/i',
            'activation_token'      => '/\bactivation_token\s+VARCHAR\(64\)\s+DEFAULT\s+NULL\b/i',
            'activation_expires_at' => '/\bactivation_expires_at\s+DATETIME\s+DEFAULT\s+NULL\b/i',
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
        $this->assertMatchesRegularExpression('/INDEX\s+idx_user_activation_token\s*\(\s*activation_token\s*\)/i', $this->schema);
    }

    public function testEnvExampleContainsAllRequiredApplicationKeys(): void
    {
        $path = dirname(__DIR__, 2) . '/.env.example';
        $this->assertFileExists($path);
        $parsed = parse_ini_file($path);
        $this->assertIsArray($parsed);

        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'SITE_URL', 'ALLOWED_EMAIL_DOMAINS'] as $key) {
            $this->assertArrayHasKey($key, $parsed, "Clé manquante dans .env.example : {$key}");
        }
        $this->assertSame('univ-amu.fr,etu.univ-amu.fr', $parsed['ALLOWED_EMAIL_DOMAINS']);
    }

    public function testInitDbScriptChecksPdoMysqlAndReferencesSchemaSql(): void
    {
        $path = dirname(__DIR__, 2) . '/sql/init_db.php';
        $this->assertFileExists($path);
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $this->assertStringContainsString("extension_loaded('pdo_mysql')", $content);
        $this->assertStringContainsString('/schema.sql', $content);
        $this->assertStringContainsString('/migrations', $content);
        $this->assertStringContainsString('sort($migrationFiles)', $content);
    }

    public function testAdminInvitationMigrationDefinesExpectedStatements(): void
    {
        $path = dirname(__DIR__, 2) . '/sql/migrations/001_admin_user_invitation.sql';
        $this->assertFileExists($path);
        $sql = file_get_contents($path);
        $this->assertIsString($sql);

        $this->assertMatchesRegularExpression('/ALTER\s+TABLE\s+users\s+MODIFY\s+COLUMN\s+password\s+VARCHAR\(255\)\s+DEFAULT\s+NULL/i', $sql);
        $this->assertMatchesRegularExpression('/ADD\s+COLUMN\s+IF\s+NOT\s+EXISTS\s+activation_token\s+VARCHAR\(64\)\s+DEFAULT\s+NULL/i', $sql);
        $this->assertMatchesRegularExpression('/ADD\s+COLUMN\s+IF\s+NOT\s+EXISTS\s+activation_expires_at\s+DATETIME\s+DEFAULT\s+NULL/i', $sql);
        $this->assertMatchesRegularExpression('/CREATE\s+INDEX\s+IF\s+NOT\s+EXISTS\s+idx_user_activation_token\s+ON\s+users\s*\(\s*activation_token\s*\)/i', $sql);
    }

    public function testSchemaDefinesStudentGroupsAndGroupMembersTablesWithCascades(): void
    {
        $this->assertMatchesRegularExpression('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+student_groups\b/i', $this->schema);
        $this->assertMatchesRegularExpression('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+group_members\b/i', $this->schema);

        $expectedPatterns = [
            'sg.name'      => '/\bname\s+VARCHAR\(50\)\s+NOT\s+NULL\b/i',
            'sg.type'      => '/\btype\s+ENUM\s*\(\s*\'TD\'\s*,\s*\'TP\'\s*\)\s+NOT\s+NULL\b/i',
            'sg.parent_id' => '/\bparent_id\s+INT\s+UNSIGNED\s+DEFAULT\s+NULL\b/i',
            'sg.status'    => '/\bstatus\s+ENUM\s*\(\s*\'provisional\'\s*,\s*\'final\'\s*\)\s+NOT\s+NULL\s+DEFAULT\s+\'provisional\'/i',
            'fk_parent'    => '/CONSTRAINT\s+fk_group_parent\s+FOREIGN\s+KEY\s*\(\s*parent_id\s*\)\s+REFERENCES\s+student_groups\s*\(\s*id\s*\)\s+ON\s+DELETE\s+CASCADE/i',
            'gm.group_id'  => '/\bgroup_id\s+INT\s+UNSIGNED\s+NOT\s+NULL\b/i',
            'gm.user_id'   => '/\buser_id\s+INT\s+UNSIGNED\s+NOT\s+NULL\b/i',
            'gm.assigned'  => '/\bassigned_at\s+DATETIME\s+DEFAULT\s+CURRENT_TIMESTAMP\b/i',
            'gm.pk'        => '/PRIMARY\s+KEY\s*\(\s*group_id\s*,\s*user_id\s*\)/i',
            'fk_gm_group'  => '/CONSTRAINT\s+fk_gm_group\s+FOREIGN\s+KEY\s*\(\s*group_id\s*\)\s+REFERENCES\s+student_groups\s*\(\s*id\s*\)\s+ON\s+DELETE\s+CASCADE/i',
            'fk_gm_user'   => '/CONSTRAINT\s+fk_gm_user\s+FOREIGN\s+KEY\s*\(\s*user_id\s*\)\s+REFERENCES\s+users\s*\(\s*id\s*\)\s+ON\s+DELETE\s+CASCADE/i',
        ];

        foreach ($expectedPatterns as $label => $pattern) {
            $this->assertMatchesRegularExpression($pattern, $this->schema, "Clause SQL attendue manquante : {$label}");
        }

        // Les 3 tables utilisent InnoDB et utf8mb4_unicode_ci
        $this->assertSame(3, substr_count($this->schema, 'ENGINE=InnoDB'));
        $this->assertSame(3, substr_count($this->schema, 'COLLATE=utf8mb4_unicode_ci'));

        // Documente l'absence de contrainte UNIQUE sur student_groups.name
        $this->assertDoesNotMatchRegularExpression('/UNIQUE\s+KEY\s+\w+\s*\(\s*name\b/i', $this->schema);
    }
}
