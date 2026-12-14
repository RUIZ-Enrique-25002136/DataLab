<?php

declare(strict_types=1);

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserModelTest extends TestCase
{
    public function testConstructorSetsDefaultOptionalProperties(): void
    {
        $hash = password_hash('secret123', PASSWORD_DEFAULT);
        $user = new User(42, 'alice@example.com', $hash, true);

        $this->assertSame(42, $user->id);
        $this->assertSame('alice@example.com', $user->email);
        $this->assertSame($hash, $user->passwordHash);
        $this->assertTrue($user->verified);
        $this->assertSame(1, $user->role);
        $this->assertNull($user->login);
        $this->assertNull($user->createdAt);
    }

    public function testConstructorPreservesAllExplicitProperties(): void
    {
        $hash = password_hash('adminPass!', PASSWORD_DEFAULT);
        $user = new User(7, 'admin@example.com', $hash, false, 3, 'super_admin-1', '2026-04-01 12:34:56');

        $this->assertSame(7, $user->id);
        $this->assertSame('admin@example.com', $user->email);
        $this->assertSame($hash, $user->passwordHash);
        $this->assertFalse($user->verified);
        $this->assertSame(3, $user->role);
        $this->assertSame('super_admin-1', $user->login);
        $this->assertSame('2026-04-01 12:34:56', $user->createdAt);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validLoginProvider(): array
    {
        return [
            'min length 3 letters'  => ['abc'],
            'min length 3 digits'   => ['123'],
            'max length 30 chars'   => [str_repeat('a', 30)],
            'underscores only'      => ['___'],
            'hyphens only'          => ['---'],
            'mixed case and chars'  => ['User_Name-2026'],
            'uppercase only'        => ['ADMIN_USER'],
            'digits and symbols'    => ['0_1-2_3-4'],
        ];
    }

    #[DataProvider('validLoginProvider')]
    public function testIsValidLoginAcceptsValidLogins(string $login): void
    {
        $this->assertTrue(User::isValidLogin($login));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLoginProvider(): array
    {
        return [
            'empty string'        => [''],
            '1 char'              => ['a'],
            '2 chars'             => ['ab'],
            '31 chars'            => [str_repeat('a', 31)],
            '100 chars'           => [str_repeat('z', 100)],
            'inner space'         => ['john doe'],
            'leading space'       => [' abc'],
            'trailing space'      => ['abc '],
            'tab character'       => ["ab\tc"],
            'carriage return'     => ["abc\r"],
            'inner newline'       => ["ab\ncd"],
            'accented letter'     => ['élève'],
            'cedilla'             => ['garçon'],
            'emoji'               => ['user🔥1'],
            'at sign'             => ['user@name'],
            'dot'                 => ['john.doe'],
            'slash'               => ['john/doe'],
            'html tag'            => ['<script>'],
            'sql quote'           => ["admin' OR '1"],
            'null byte'           => ["abc\0def"],
        ];
    }

    #[DataProvider('invalidLoginProvider')]
    public function testIsValidLoginRejectsInvalidLogins(string $login): void
    {
        $this->assertFalse(User::isValidLogin($login));
    }

    public function testIsValidLoginTrailingNewlineRegexQuirk(): void
    {
        // Documente le comportement PCRE actuel de /^[A-Za-z0-9_-]{3,30}$/ sans modificateur D ni \z
        $this->assertTrue(User::isValidLogin("abc\n"));
    }

    public function testVerifyPasswordHandlesCaseUnicodeSpacesAndCorruptedHash(): void
    {
        $secret = ' P@ssw0rd éàü 🔒 ! ';
        $user = new User(1, 'u@example.com', password_hash($secret, PASSWORD_DEFAULT), true);

        $this->assertTrue($user->verifyPassword($secret));
        $this->assertFalse($user->verifyPassword(trim($secret)));
        $this->assertFalse($user->verifyPassword(strtolower($secret)));
        $this->assertFalse($user->verifyPassword(''));

        $corrupted = new User(2, 'bad@example.com', 'not-a-valid-hash', true);
        $this->assertFalse($corrupted->verifyPassword('anything'));
        $this->assertFalse($corrupted->verifyPassword('not-a-valid-hash'));
    }
}
