<?php

declare(strict_types=1);

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class RouterTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testDispatchesMatchingRouteAndInvokesOnlyMatchedFactory(): void
    {
        $invoked = [];
        $capturedRequest = null;

        $dummyController = new class($capturedRequest) {
            public mixed $received = null;

            public function __construct(private mixed &$captured)
            {
            }

            public function handle(Request $request): Response
            {
                $this->captured = $request;
                return new Response('matched:' . $request->get('x', ''), 200);
            }
        };

        $dummyClass = $dummyController::class;
        $factories = [
            $dummyClass => function () use (&$invoked, $dummyController) {
                $invoked[] = 'matched';
                return $dummyController;
            },
            'App\\Controller\\UnusedController' => function () use (&$invoked) {
                $invoked[] = 'unused';
                return new stdClass();
            },
        ];

        $routes = [
            ['GET', '/other', ['App\\Controller\\UnusedController', 'index'], 'Other', true],
            ['POST', '/target', [$dummyClass, 'handle']],
        ];

        $router = new Router($routes, $factories, DatabaseTestHelper::createView());
        $request = new Request([], ['x' => 'ok'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/target/']);

        $response = $router->dispatch($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('matched:ok', $response->getContent());
        $this->assertSame(['matched'], $invoked);
        $this->assertSame($request, $capturedRequest);
    }

    public function testReturns404ForUnknownPathAndEscapesPathAgainstXss(): void
    {
        $router = new Router([], [], DatabaseTestHelper::createView());
        $request = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/<script>alert(1)</script>',
        ]);

        $response = $router->dispatch($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('n&#039;existe pas', $response->getContent());
        $this->assertStringContainsString('Page introuvable', $response->getContent());
        $this->assertStringNotContainsString('<script>alert(1)</script>', $response->getContent());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $response->getContent());
    }

    public function testReturns405WithAllowHeaderForSingleAllowedMethod(): void
    {
        $routes = [
            ['GET', '/only-get', ['Dummy', 'index']],
        ];
        $router = new Router($routes, [], DatabaseTestHelper::createView());
        $request = new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/only-get']);

        $response = $router->dispatch($request);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->getHeaders()['Allow'] ?? null);
        $this->assertStringContainsString('existe, mais pas pour ce type de requête.', $response->getContent());
        $this->assertStringContainsString('<strong>/only-get</strong>', $response->getContent());
    }

    public function testReturns405WithDeduplicatedMultipleAllowedMethods(): void
    {
        $routes = [
            ['GET', '/dual', ['Dummy', 'show']],
            ['POST', '/dual', ['Dummy', 'submit']],
            ['GET', '/dual', ['Dummy', 'duplicate']],
        ];
        $router = new Router($routes, [], DatabaseTestHelper::createView());
        $request = new Request([], [], ['REQUEST_METHOD' => 'DELETE', 'REQUEST_URI' => '/dual']);

        $response = $router->dispatch($request);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, POST', $response->getHeaders()['Allow'] ?? null);
    }

    public function testReturns405ForHeadRequestOnGetRoute(): void
    {
        $routes = [
            ['GET', '/home', ['Dummy', 'index']],
        ];
        $router = new Router($routes, [], DatabaseTestHelper::createView());
        $request = new Request([], [], ['REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => '/home']);

        $response = $router->dispatch($request);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET', $response->getHeaders()['Allow'] ?? null);
    }

    public function testMatchesRouteWhenQueryStringIsPresent(): void
    {
        $controller = new class {
            public function verify(Request $request): Response
            {
                return new Response('token=' . (string) $request->get('token', ''), 200);
            }
        };

        $router = new Router(
            [['GET', '/verify', [$controller::class, 'verify']]],
            [$controller::class => fn() => $controller],
            DatabaseTestHelper::createView()
        );

        $request = new Request(['token' => 'abc'], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/verify?token=abc']);
        $response = $router->dispatch($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('token=abc', $response->getContent());
    }

    public function test405EscapesPathAgainstXss(): void
    {
        $xssPath = '/"onmouseover="alert(1)';
        $routes = [
            ['POST', $xssPath, ['Dummy', 'submit']],
        ];
        $router = new Router($routes, [], DatabaseTestHelper::createView());
        $request = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $xssPath]);

        $response = $router->dispatch($request);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertStringNotContainsString($xssPath, $response->getContent());
        $this->assertStringContainsString('&quot;onmouseover=&quot;alert(1)', $response->getContent());
    }

    public function testPathMatchingIsCaseSensitive(): void
    {
        $controller = new class {
            public function ok(Request $request): Response
            {
                return new Response('ok', 200);
            }
        };

        $router = new Router(
            [['GET', '/adminRole', [$controller::class, 'ok']]],
            [$controller::class => fn() => $controller],
            DatabaseTestHelper::createView()
        );

        $rExact = $router->dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminRole/']));
        $rLower = $router->dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/adminrole']));

        $this->assertSame(200, $rExact->getStatusCode());
        $this->assertSame(404, $rLower->getStatusCode());
    }

    public function testFirstMatchingRouteWinsWhenDuplicatesExist(): void
    {
        $c1 = new class {
            public function act(Request $request): Response
            {
                return new Response('first', 200);
            }
        };
        $c2 = new class {
            public function act(Request $request): Response
            {
                return new Response('second', 200);
            }
        };

        $router = new Router(
            [
                ['GET', '/dup', [$c1::class, 'act']],
                ['GET', '/dup', [$c2::class, 'act']],
            ],
            [
                $c1::class => fn() => $c1,
                $c2::class => fn() => $c2,
            ],
            DatabaseTestHelper::createView()
        );

        $response = $router->dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/dup']));
        $this->assertSame('first', $response->getContent());
    }
}
