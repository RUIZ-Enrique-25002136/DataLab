<?php

declare(strict_types=1);

use App\Core\Env;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class EnvTest extends TestCase
{
    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        DatabaseTestHelper::resetGlobals();
    }

    private function createTempEnv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'datalab_env_');
        $this->assertIsString($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function testGetReturnsNullOrDefaultBeforeLoading(): void
    {
        $this->assertNull(Env::get('DB_HOST'));
        $this->assertSame('localhost', Env::get('DB_HOST', 'localhost'));
    }

    public function testLoadsStandardQuotedCommentsAndUrlValues(): void
    {
        $file = $this->createTempEnv(<<<'ENV'
            ; Commentaire INI point-virgule
            # Commentaire dièse
            DB_HOST=127.0.0.1
            DB_PORT=3306
            DB_NAME=sae_s3
            DB_USER="datalab_user"
            DB_PASS='p@ss=w0rd!#$'
            SITE_URL=https://datalab.example.com:8443/app
            QUOTED_SPACES="hello world"
            EMPTY_VAL=""
            ENV);

        Env::charger($file);

        $this->assertSame('127.0.0.1', Env::get('DB_HOST'));
        $this->assertSame('3306', Env::get('DB_PORT'));
        $this->assertSame('sae_s3', Env::get('DB_NAME'));
        $this->assertSame('datalab_user', Env::get('DB_USER'));
        $this->assertSame('p@ss=w0rd!#$', Env::get('DB_PASS'));
        $this->assertSame('https://datalab.example.com:8443/app', Env::get('SITE_URL'));
        $this->assertSame('hello world', Env::get('QUOTED_SPACES'));
        $this->assertSame('', Env::get('EMPTY_VAL', 'default'));
        $this->assertNull(Env::get('MISSING_KEY'));
        $this->assertSame('fallback', Env::get('MISSING_KEY', 'fallback'));
    }

    public function testReloadingEnvReplacesPreviousValues(): void
    {
        $first = $this->createTempEnv("KEY_A=first\nKEY_ONLY_FIRST=1\n");
        $second = $this->createTempEnv("KEY_A=second\nKEY_B=added\n");

        Env::charger($first);
        $this->assertSame('first', Env::get('KEY_A'));
        $this->assertSame('1', Env::get('KEY_ONLY_FIRST'));

        Env::charger($second);
        $this->assertSame('second', Env::get('KEY_A'));
        $this->assertSame('added', Env::get('KEY_B'));
        $this->assertNull(Env::get('KEY_ONLY_FIRST'));
    }

    public function testExampleEnvFileParsesCleanly(): void
    {
        Env::charger(dirname(__DIR__, 2) . '/.env.example');

        $this->assertSame('localhost', Env::get('DB_HOST'));
        $this->assertSame('3306', Env::get('DB_PORT'));
        $this->assertSame('sae_s3', Env::get('DB_NAME'));
        $this->assertSame('root', Env::get('DB_USER'));
        $this->assertSame('change_me', Env::get('DB_PASS'));
        $this->assertSame('http://localhost:8000', Env::get('SITE_URL'));
    }

    public function testIniScannerNormalBehaviorOnUnquotedBooleanAndNullKeywords(): void
    {
        // Documente le comportement réel de parse_ini_file() sans INI_SCANNER_RAW
        $file = $this->createTempEnv("VAL_FALSE=false\nVAL_NULL=null\nVAL_TRUE=true\nQUOTED_FALSE=\"false\"\n");

        Env::charger($file);

        $this->assertSame('', Env::get('VAL_FALSE'));
        $this->assertSame('', Env::get('VAL_NULL'));
        $this->assertSame('1', Env::get('VAL_TRUE'));
        $this->assertSame('false', Env::get('QUOTED_FALSE'));
    }

    public function testMissingEnvFileTerminatesWithConfigurationError(): void
    {
        $autoload = dirname(__DIR__, 2) . '/autoload.php';
        $code = sprintf(
            'require %s; App\Core\Env::charger(%s);',
            var_export($autoload, true),
            var_export('/tmp/definitely_missing_datalab_' . uniqid() . '.env', true)
        );

        $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
        $output = [];
        $exitCode = 0;
        exec($cmd . ' 2>&1', $output, $exitCode);

        $this->assertStringContainsString('Erreur configuration : fichier .env introuvable.', implode("\n", $output));
    }

    public function testMalformedEnvFileTerminatesWithUnreadableError(): void
    {
        $file = $this->createTempEnv("INVALID_LINE=[unclosed_section\nBAD=a\"b\"c\"d\n");
        $autoload = dirname(__DIR__, 2) . '/autoload.php';
        $code = sprintf(
            'require %s; @App\Core\Env::charger(%s);',
            var_export($autoload, true),
            var_export($file, true)
        );

        $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code);
        $output = [];
        $exitCode = 0;
        exec($cmd . ' 2>&1', $output, $exitCode);

        $this->assertStringContainsString('Erreur configuration : fichier .env illisible.', implode("\n", $output));
    }

    public function testHandlesZeroValueEmptyUnquotedDuplicateKeysSpacesAndUtf8(): void
    {
        $file = $this->createTempEnv(<<<'ENV'
            ZERO_VAL = 0
            EMPTY_UNQUOTED =
            DUP_KEY = first
            DUP_KEY = second
            UTF8_VAL = "Été à Aix-Marseille"
            ENV);

        Env::charger($file);

        $this->assertSame('0', Env::get('ZERO_VAL', 'fallback'));
        $this->assertSame('', Env::get('EMPTY_UNQUOTED', 'fallback'));
        $this->assertSame('second', Env::get('DUP_KEY'));
        $this->assertSame('Été à Aix-Marseille', Env::get('UTF8_VAL'));
    }

    public function testFlattensIniSectionsAndReturnsNullForMissingKeyAfterLoad(): void
    {
        $file = $this->createTempEnv("[database]\nDB_HOST=10.0.0.1\n[app]\nSITE_URL=https://datalab.test\n");

        Env::charger($file);

        $this->assertSame('10.0.0.1', Env::get('DB_HOST'));
        $this->assertSame('https://datalab.test', Env::get('SITE_URL'));
        $this->assertNull(Env::get('database'));
    }
}
