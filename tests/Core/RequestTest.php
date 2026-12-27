<?php

declare(strict_types=1);

use App\Core\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class RequestTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testDefaultsWhenConstructedWithEmptyArrays(): void
    {
        $request = new Request();

        $this->assertSame('GET', $request->getMethod());
        $this->assertFalse($request->isPost());
        $this->assertSame('/', $request->getPath());
        $this->assertNull($request->get('missing'));
        $this->assertSame('fallback', $request->get('missing', 'fallback'));
        $this->assertSame([], $request->getPost());
        $this->assertSame([], $request->getQuery());
    }

    public function testCreateFromGlobalsCapturesSuperglobals(): void
    {
        $_GET = ['page' => '3', 'shared' => 'from_get'];
        $_POST = ['email' => 'alice@example.com', 'shared' => 'from_post'];
        $_SERVER = ['REQUEST_METHOD' => 'post', 'REQUEST_URI' => '/account/?page=3'];

        $request = Request::createFromGlobals();

        $this->assertSame('POST', $request->getMethod());
        $this->assertTrue($request->isPost());
        $this->assertSame('/account', $request->getPath());
        $this->assertSame('alice@example.com', $request->get('email'));
        $this->assertSame('from_post', $request->get('shared'));
        $this->assertSame('3', $request->get('page'));
        $this->assertSame($_POST, $request->getPost());
        $this->assertSame($_GET, $request->getQuery());
    }

    /**
     * @return array<string, array{mixed, string, bool}>
     */
    public static function methodProvider(): array
    {
        return [
            'uppercase GET'   => ['GET', 'GET', false],
            'lowercase get'   => ['get', 'GET', false],
            'uppercase POST'  => ['POST', 'POST', true],
            'lowercase post'  => ['post', 'POST', true],
            'mixed case PoSt' => ['PoSt', 'POST', true],
            'PUT'             => ['put', 'PUT', false],
            'DELETE'          => ['delete', 'DELETE', false],
            'PATCH'           => ['patch', 'PATCH', false],
            'HEAD'            => ['head', 'HEAD', false],
            'OPTIONS'         => ['options', 'OPTIONS', false],
            'non-string int'  => [123, 'GET', false],
            'non-string null' => [null, 'GET', false],
            'non-string arr'  => [['POST'], 'GET', false],
        ];
    }

    #[DataProvider('methodProvider')]
    public function testGetMethodAndIsPost(mixed $rawMethod, string $expectedMethod, bool $expectedIsPost): void
    {
        $request = new Request([], [], ['REQUEST_METHOD' => $rawMethod]);

        $this->assertSame($expectedMethod, $request->getMethod());
        $this->assertSame($expectedIsPost, $request->isPost());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function pathProvider(): array
    {
        return [
            'root'                    => ['/', '/'],
            'multiple slashes root'   => ['///', '/'],
            'empty string'            => ['', '/'],
            'simple route'            => ['/login', '/login'],
            'trailing slash'          => ['/login/', '/login'],
            'multiple trailing slash' => ['/account/password///', '/account/password'],
            'with query string'       => ['/verify?token=abc123&ref=mail', '/verify'],
            'trailing slash + query'  => ['/members/?page=2', '/members'],
            'with fragment'           => ['/legal-notice#rgpd', '/legal-notice'],
            'query and fragment'      => ['/members?page=2#top', '/members'],
            'nested path'             => ['/account/delete', '/account/delete'],
            'case preserved'          => ['/adminRole', '/adminRole'],
            'percent encoded'         => ['/user%20page', '/user%20page'],
            'malformed uri'           => ['http://:80', '/'],
            'non-string int'          => [42, '/'],
            'non-string null'         => [null, '/'],
            'non-string array'        => [['/login'], '/'],
            'query only'              => ['?page=2', '/'],
            'fragment only'           => ['#section', '/'],
            'interior double slash'   => ['/a//b/', '/a//b'],
            'falsy zero path'         => ['0', '/'],
            'leading slash zero'      => ['/0', '/0'],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testGetPathNormalization(mixed $uri, string $expectedPath): void
    {
        $request = new Request([], [], ['REQUEST_URI' => $uri]);

        $this->assertSame($expectedPath, $request->getPath());
    }

    public function testGetPrecedenceAndFalsyValues(): void
    {
        $request = new Request(
            get: [
                'only_get'   => 'g',
                'both'       => 'g_both',
                'null_post'  => 'g_fallback',
                'zero_post'  => 'g_zero',
                'empty_post' => 'g_empty',
                'false_post' => 'g_false',
            ],
            post: [
                'only_post'  => 'p',
                'both'       => 'p_both',
                'null_post'  => null,
                'zero_post'  => '0',
                'empty_post' => '',
                'false_post' => false,
            ],
        );

        $this->assertSame('g', $request->get('only_get'));
        $this->assertSame('p', $request->get('only_post'));
        $this->assertSame('p_both', $request->get('both'));
        $this->assertSame('g_fallback', $request->get('null_post'));
        $this->assertSame('0', $request->get('zero_post'));
        $this->assertSame('', $request->get('empty_post'));
        $this->assertFalse($request->get('false_post'));
        $this->assertSame('default_val', $request->get('nonexistent', 'default_val'));
    }

    public function testCreateFromGlobalsSnapshotsSuperglobalsAndNullPostFallsBackToDefault(): void
    {
        $_GET = ['a' => '1'];
        $_POST = ['b' => '2', 'nullable' => null];
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => 'https://example.com/members/?a=1'];

        $request = Request::createFromGlobals();
        $_GET['a'] = 'mutated';
        $_POST['b'] = 'mutated';
        $_SERVER['REQUEST_URI'] = '/mutated';

        $this->assertSame('1', $request->get('a'));
        $this->assertSame('2', $request->get('b'));
        $this->assertSame('/members', $request->getPath());
        $this->assertSame('fallback', $request->get('nullable', 'fallback'));
    }
}
