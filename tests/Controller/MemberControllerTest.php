<?php

declare(strict_types=1);

use App\Controller\MemberController;
use App\Core\Request;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class MemberControllerTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repo;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo();
        $this->repo = new UserRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    private function makeController(): MemberController
    {
        return new MemberController($this->repo, DatabaseTestHelper::createView(['currentPath' => '/members']));
    }

    public function testRedirectsUnauthenticatedVisitorToLogin(): void
    {
        $response = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
    }

    public function testEmptyVerifiedMembersListShowsSingularZeroAndNoPagination(): void
    {
        DatabaseTestHelper::insertUser($this->pdo, 'unv@example.com', 'unv', 'Pass1234', verified: false);
        $_SESSION['user'] = ['id' => 1, 'email' => 'viewer@example.com'];

        $response = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']));
        $html = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        // Régression PR #80 : Layout n'émet plus noindex et members.php ne gère plus le singulier
        $this->assertStringNotContainsString('noindex, nofollow', $html);
        $this->assertStringContainsString('0 membres inscrits.', $html);
        $this->assertStringContainsString('Aucun membre pour le moment.', $html);
        $this->assertStringNotContainsString('aria-label="Pagination"', $html);
    }

    public function testSingleVerifiedMemberShowsSingularCountAndHandlesLegacyNullLogin(): void
    {
        $id = DatabaseTestHelper::insertUser($this->pdo, 'solo@example.com', null, 'Pass1234', verified: true, createdAt: null);
        $_SESSION['user'] = ['id' => $id, 'email' => 'solo@example.com'];

        $html = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))->getContent();

        $this->assertStringContainsString('1 membres inscrits.', $html);
        $this->assertStringContainsString("Membre n°{$id}", $html);
        $this->assertStringNotContainsString('aria-label="Pagination"', $html);
    }

    public function testPaginationAcrossMultiplePagesAndOrdering(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $day = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            DatabaseTestHelper::insertUser(
                $this->pdo,
                "user{$i}@example.com",
                "member_{$day}",
                'Pass1234',
                verified: true,
                createdAt: "2026-01-{$day} 12:00:00"
            );
        }
        // Add 3 unverified users that must NOT appear
        for ($j = 1; $j <= 3; $j++) {
            DatabaseTestHelper::insertUser($this->pdo, "unv{$j}@example.com", "hidden_{$j}", 'Pass1234', verified: false);
        }

        $_SESSION['user'] = ['id' => 1, 'email' => 'user1@example.com'];

        // Page 1: members 25..16
        $p1 = $this->makeController()->index(new Request(['page' => '1'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members?page=1']))->getContent();
        $this->assertStringContainsString('25 membres inscrits.', $p1);
        $this->assertStringContainsString('Page 1 sur 3', $p1);
        $this->assertStringNotContainsString('« Précédent', $p1);
        $this->assertStringContainsString('/members?page=2', $p1);
        $this->assertStringContainsString('member_25', $p1);
        $this->assertStringContainsString('member_16', $p1);
        $this->assertStringNotContainsString('member_15', $p1);
        $this->assertStringNotContainsString('hidden_1', $p1);

        // Page 2: members 15..06
        $p2 = $this->makeController()->index(new Request(['page' => '2'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members?page=2']))->getContent();
        $this->assertStringContainsString('Page 2 sur 3', $p2);
        $this->assertStringContainsString('/members?page=1', $p2);
        $this->assertStringContainsString('/members?page=3', $p2);
        $this->assertStringContainsString('member_15', $p2);
        $this->assertStringContainsString('member_06', $p2);

        // Page 3: members 05..01
        $p3 = $this->makeController()->index(new Request(['page' => '3'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members?page=3']))->getContent();
        $this->assertStringContainsString('Page 3 sur 3', $p3);
        $this->assertStringContainsString('/members?page=2', $p3);
        $this->assertStringNotContainsString('Suivant »', $p3);
        $this->assertStringContainsString('member_05', $p3);
        $this->assertStringContainsString('member_01', $p3);
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function invalidOrBoundaryPageProvider(): array
    {
        return [
            'zero'       => ['0', 1],
            'negative'   => ['-5', 1],
            'text'       => ['abc', 1],
            'float'      => ['1.5', 1],
            'empty'      => ['', 1],
            'beyond max' => ['999', 2],
            'huge int'   => ['9999999', 2],
        ];
    }

    #[DataProvider('invalidOrBoundaryPageProvider')]
    public function testInvalidOrOutOfRangePageParametersAreClamped(mixed $rawPage, int $expectedPage): void
    {
        for ($i = 1; $i <= 12; $i++) {
            DatabaseTestHelper::insertUser($this->pdo, "m{$i}@example.com", "mem_{$i}", 'Pass1234', verified: true);
        }
        $_SESSION['user'] = ['id' => 1, 'email' => 'm1@example.com'];

        $html = $this->makeController()->index(new Request(['page' => $rawPage], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))->getContent();

        $this->assertStringContainsString("Page {$expectedPage} sur 2", $html);
    }

    public function testExactPerPageBoundary10Vs11Members(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            DatabaseTestHelper::insertUser($this->pdo, "b{$i}@example.com", "bound_{$i}", 'Pass1234', verified: true, createdAt: '2026-04-05 10:00:00');
        }
        $_SESSION['user'] = ['id' => 1, 'email' => 'b1@example.com'];

        $html10 = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))->getContent();
        $this->assertStringContainsString('10 membres inscrits.', $html10);
        $this->assertStringContainsString('05/04/2026', $html10);
        $this->assertStringNotContainsString('aria-label="Pagination"', $html10);

        DatabaseTestHelper::insertUser($this->pdo, 'b11@example.com', 'bound_11', 'Pass1234', verified: true);
        $html11 = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))->getContent();
        $this->assertStringContainsString('11 membres inscrits.', $html11);
        $this->assertStringContainsString('Page 1 sur 2', $html11);
    }

    public function testEmptySessionArrayRedirectsAndMemberEmailsAreNeverExposed(): void
    {
        $_SESSION['user'] = [];
        $rEmpty = $this->makeController()->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']));
        $this->assertSame(302, $rEmpty->getStatusCode());
        $this->assertSame('/login', $rEmpty->getHeaders()['Location'] ?? null);

        $id = DatabaseTestHelper::insertUser($this->pdo, 'private_email@example.com', 'public_nick', 'Pass1234', verified: true);
        $_SESSION['user'] = ['id' => $id, 'email' => 'viewer@example.com'];

        $html = $this->makeController()->index(new Request(['page' => ['2']], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/members']))->getContent();
        $this->assertStringContainsString('public_nick', $html);
        $this->assertStringNotContainsString('private_email@example.com', $html);
    }
}
