<?php

declare(strict_types=1);

use App\Core\Csrf;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class CsrfEdgeCasesTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testTokenIs64LowercaseHexCharacters(): void
    {
        $token = Csrf::token();

        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function testDistinctSessionsGenerateDistinctTokens(): void
    {
        $tokens = [];
        for ($i = 0; $i < 10; $i++) {
            $_SESSION = [];
            $tokens[] = Csrf::token();
        }

        $this->assertCount(10, array_unique($tokens));
    }

    public function testRegeneratesTokenWhenSessionEntryIsEmptyString(): void
    {
        $_SESSION['csrf'] = '';
        $token = Csrf::token();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame($token, $_SESSION['csrf']);
    }

    public function testRegeneratesTokenWhenSessionEntryIsNull(): void
    {
        $_SESSION['csrf'] = null;
        $token = Csrf::token();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function testCheckRejectsMissingPostCsrfField(): void
    {
        Csrf::token();
        unset($_POST['csrf']);

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsEmptyPostCsrfWhenSessionHasToken(): void
    {
        Csrf::token();
        $_POST['csrf'] = '';

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsValidFormatPostTokenWhenSessionIsEmpty(): void
    {
        $_POST['csrf'] = str_repeat('a', 64);

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsTruncatedTokenPrefix(): void
    {
        $token = Csrf::token();
        $_POST['csrf'] = substr($token, 0, 63);

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsTokenWithTrailingSpace(): void
    {
        $token = Csrf::token();
        $_POST['csrf'] = $token . ' ';

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsTokenWithLeadingSpace(): void
    {
        $token = Csrf::token();
        $_POST['csrf'] = ' ' . $token;

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsUppercaseHexVariant(): void
    {
        // Force a token containing hex letters a-f so strtoupper differs
        $_SESSION['csrf'] = str_repeat('ab', 32);
        $_POST['csrf'] = str_repeat('AB', 32);

        $this->assertFalse(Csrf::check());
    }

    public function testCheckRejectsSingleBitFlippedToken(): void
    {
        $token = Csrf::token();
        $last = $token[63];
        $flipped = $last === '0' ? '1' : '0';
        $_POST['csrf'] = substr($token, 0, 63) . $flipped;

        $this->assertFalse(Csrf::check());
    }

    public function testCheckCanSucceedRepeatedlyWithinSameSession(): void
    {
        $token = Csrf::token();
        $_POST['csrf'] = $token;

        $this->assertTrue(Csrf::check());
        $this->assertTrue(Csrf::check());
        $this->assertSame($token, Csrf::token());
    }

    public function testRegeneratesTokenWhenSessionEntryIsStringZero(): void
    {
        $_SESSION['csrf'] = '0';
        $token = Csrf::token();

        $this->assertSame(64, strlen($token));
        $this->assertNotSame('0', $token);
    }

    public function testCheckThrowsTypeErrorWhenPostCsrfIsArray(): void
    {
        // Documente le vecteur de crash 500 quand un client envoie csrf[]=foo
        Csrf::token();
        $_POST['csrf'] = ['injected_array'];

        $this->expectException(TypeError::class);
        Csrf::check();
    }

    public function testCheckRejectsNullAndAcceptsFalsyStringZeroSessionToken(): void
    {
        Csrf::token();
        $_POST['csrf'] = null;
        $this->assertFalse(Csrf::check());

        // Csrf::check() teste `$token !== ''` alors que Csrf::token() teste `empty()`
        $_SESSION['csrf'] = '0';
        $_POST['csrf'] = '0';
        $this->assertTrue(Csrf::check());
    }
}
