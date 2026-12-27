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
        $this->assertNull($user->activationExpiresAt);
    }

    public function testConstructorPreservesAllExplicitProperties(): void
    {
        $hash = password_hash('adminPass!', PASSWORD_DEFAULT);
        $user = new User(7, 'admin@example.com', $hash, false, 3, 'super_admin-1', '2026-04-01 12:34:56', '2026-04-08 12:34:56');

        $this->assertSame(7, $user->id);
        $this->assertSame('admin@example.com', $user->email);
        $this->assertSame($hash, $user->passwordHash);
        $this->assertFalse($user->verified);
        $this->assertSame(3, $user->role);
        $this->assertSame('super_admin-1', $user->login);
        $this->assertSame('2026-04-01 12:34:56', $user->createdAt);
        $this->assertSame('2026-04-08 12:34:56', $user->activationExpiresAt);
    }

    public function testNullablePasswordHashRejectsAnyPassword(): void
    {
        $invited = new User(9, 'invite@etu.univ-amu.fr', null, false, 1, null, null, '2099-01-01 00:00:00');
        $this->assertNull($invited->passwordHash);
        $this->assertFalse($invited->verifyPassword(''));
        $this->assertFalse($invited->verifyPassword('anything'));
        $this->assertFalse($invited->verifyPassword('null'));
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

        $emptyHash = new User(3, 'empty@example.com', '', true);
        $this->assertFalse($emptyHash->verifyPassword(''));
        $this->assertFalse($emptyHash->verifyPassword('anything'));
    }

    public function testRoleConstantsAndRolesMap(): void
    {
        $this->assertSame(1, User::ROLE_STUDENT);
        $this->assertSame(2, User::ROLE_TEACHER);
        $this->assertSame(3, User::ROLE_ADMIN);
        $this->assertSame([
            1 => 'Élève',
            2 => 'Professeur',
            3 => 'Admin',
        ], User::ROLES);
    }

    /**
     * @return array<string, array{int, ?string, string}>
     */
    public static function displayNameProvider(): array
    {
        return [
            'normal login'       => [5, 'alice', 'alice'],
            'null login'         => [42, null, 'Membre n°42'],
            'zero id null login' => [0, null, 'Membre n°0'],
            'empty string login' => [7, '', ''],
            'zero string login'  => [8, '0', '0'],
        ];
    }

    #[DataProvider('displayNameProvider')]
    public function testDisplayNameReturnsLoginOrFallback(int $id, ?string $login, string $expected): void
    {
        $user = new User($id, 'u@example.com', 'hash', true, 1, $login);
        $this->assertSame($expected, $user->displayName());
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function isAdminProvider(): array
    {
        return [
            'negative'   => [-1, false],
            'zero'       => [0, false],
            'student'    => [User::ROLE_STUDENT, false],
            'teacher'    => [User::ROLE_TEACHER, false],
            'admin'      => [User::ROLE_ADMIN, true],
            'above max'  => [4, false],
            'large int'  => [999, false],
        ];
    }

    #[DataProvider('isAdminProvider')]
    public function testIsAdminChecksStrictEqualityWithRoleAdmin(int $role, bool $expected): void
    {
        $user = new User(1, 'u@example.com', 'hash', true, $role);
        $this->assertSame($expected, $user->isAdmin());
    }

    /**
     * @return array<string, array{string, string[], bool}>
     */
    public static function allowedEmailDomainProvider(): array
    {
        $amu = ['univ-amu.fr', 'etu.univ-amu.fr'];

        return [
            'exact student domain'          => ['alice@etu.univ-amu.fr', $amu, true],
            'exact staff domain'            => ['bob@univ-amu.fr', $amu, true],
            'mixed case and spaces'         => ["  Alice.Dupont@ETU.UNIV-AMU.FR\t\n", $amu, true],
            'allowed list with spaces/case' => ['a@univ-amu.fr', ['  UNIV-AMU.FR  ', '', '   '], true],
            'plus addressing allowed'       => ['alice+test@univ-amu.fr', $amu, true],
            'quoted local part with at'     => ['"a@b"@univ-amu.fr', $amu, true],
            'only empty allowed entries'    => ['alice@univ-amu.fr', ['', '   '], false],
            'empty allowed list'            => ['alice@univ-amu.fr', [], false],
            'at-prefixed allowed domain'    => ['alice@univ-amu.fr', ['@univ-amu.fr'], false],
            'external domain'               => ['alice@gmail.com', $amu, false],
            'prefix spoof'                  => ['alice@eviluniv-amu.fr', $amu, false],
            'suffix spoof'                  => ['alice@univ-amu.fr.evil.com', $amu, false],
            'deep subdomain'                => ['alice@sub.etu.univ-amu.fr', $amu, false],
            'trailing dot domain'           => ['alice@univ-amu.fr.', $amu, false],
            'missing local part'            => ['@univ-amu.fr', $amu, false],
            'missing domain'                => ['alice@', $amu, false],
            'empty email'                   => ['', $amu, false],
            'whitespace email'              => ['   ', $amu, false],
            'plain text'                    => ['not-an-email', $amu, false],
            'null byte'                     => ["alice\0@univ-amu.fr", $amu, false],
            'newline injection'             => ["alice@univ-amu.fr\r\nBcc:x@y.fr", $amu, false],
            'ip literal explicitly allowed' => ['alice@[127.0.0.1]', ['[127.0.0.1]'], true],
            'ip literal not in list'        => ['alice@[127.0.0.1]', $amu, false],
            'bare ip rejected by filter'    => ['alice@127.0.0.1', ['127.0.0.1'], false],
            'unicode domain rejected'       => ['alice@université.fr', ['université.fr'], false],
            'duplicate allowed entries'     => ['alice@univ-amu.fr', ['univ-amu.fr', 'univ-amu.fr'], true],
        ];
    }

    /**
     * @param string[] $allowedDomains
     */
    #[DataProvider('allowedEmailDomainProvider')]
    public function testIsAllowedEmailDomainEdgeCases(string $email, array $allowedDomains, bool $expected): void
    {
        $this->assertSame($expected, User::isAllowedEmailDomain($email, $allowedDomains));
    }
}
