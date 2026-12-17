<?php

use App\Models\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private function makeUser(string $password, bool $verified = true): User
    {
        return new User(1, 'test@example.com', password_hash($password, PASSWORD_DEFAULT), $verified);
    }

    public function testVerifyPasswordAcceptsCorrectPassword(): void
    {
        $this->assertTrue($this->makeUser('motdepasse')->verifyPassword('motdepasse'));
    }

    public function testVerifyPasswordRejectsWrongPassword(): void
    {
        $this->assertFalse($this->makeUser('motdepasse')->verifyPassword('mauvais'));
    }

    public function testPasswordIsStoredHashed(): void
    {
        $user = $this->makeUser('motdepasse');
        $this->assertNotSame('motdepasse', $user->passwordHash);
        $this->assertStringStartsWith('$2y$', $user->passwordHash);
    }

    public function testVerifiedFlagIsKept(): void
    {
        $this->assertFalse($this->makeUser('motdepasse', false)->verified);
        $this->assertTrue($this->makeUser('motdepasse', true)->verified);
    }
    
    public function testInvitedUserCannotVerifyPasswordWithoutHash(): void
    {
        $user = new User(1, 'invite@etu.univ-amu.fr', null, false);
        $this->assertFalse($user->verifyPassword('motdepasse'));
        $this->assertFalse($user->verifyPassword(''));
    }

    public function testAllowedDomainsAcceptsConfiguredDomain(): void
    {
        $this->assertTrue(User::isAllowedEmailDomain('prof@univ-amu.fr', ['univ-amu.fr', 'etu.univ-amu.fr']));
    }

        public function testAllowedDomainsChecksExactMatchAndRejectsInvalidEmails(): void
    {
        $amu = ['univ-amu.fr', 'etu.univ-amu.fr'];

        $this->assertTrue(User::isAllowedEmailDomain('prenom.nom@etu.univ-amu.fr', $amu));
        $this->assertTrue(User::isAllowedEmailDomain('  Alice.Dupont@ETU.UNIV-AMU.FR  ', $amu));
        $this->assertTrue(User::isAllowedEmailDomain('etudiant@autre-univ.fr', ['autre-univ.fr']));

        $this->assertFalse(User::isAllowedEmailDomain('alice@gmail.com', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('alice@fakeuniv-amu.fr', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('alice@univ-amu.fr.evil.com', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('alice@sub.etu.univ-amu.fr', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('pas-un-email', $amu));
        $this->assertFalse(User::isAllowedEmailDomain('prof@univ-amu.fr', []));
    }
}
