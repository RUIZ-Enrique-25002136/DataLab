<?php

declare(strict_types=1);

use App\Core\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testDefaultConstructorValues(): void
    {
        $response = new Response();

        $this->assertSame('', $response->getContent());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getHeaders());
    }

    public function testCustomConstructorValues(): void
    {
        $response = new Response('<h1>OK</h1>', 201, ['Content-Type' => 'text/html; charset=UTF-8']);

        $this->assertSame('<h1>OK</h1>', $response->getContent());
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['Content-Type' => 'text/html; charset=UTF-8'], $response->getHeaders());
    }

    public function testWithHeaderIsImmutableAndChains(): void
    {
        $original = new Response('body', 200, ['X-First' => 'one']);
        $updated = $original
            ->withHeader('X-Second', 'two')
            ->withHeader('X-First', 'overwritten');

        $this->assertNotSame($original, $updated);
        $this->assertSame(['X-First' => 'one'], $original->getHeaders());
        $this->assertSame(['X-First' => 'overwritten', 'X-Second' => 'two'], $updated->getHeaders());
        $this->assertSame('body', $updated->getContent());
        $this->assertSame(200, $updated->getStatusCode());
    }

    public function testRedirectCreates302WithLocationHeaderAndEmptyContent(): void
    {
        $response = Response::redirect('/login');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame(['Location' => '/login'], $response->getHeaders());
    }

    public function testRedirectAcceptsCustomStatusCode(): void
    {
        $response = Response::redirect('/new-location', 301);

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(['Location' => '/new-location'], $response->getHeaders());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSendOutputsContentAndSetsHttpStatusCode(): void
    {
        $response = (new Response('<p>Hello DataLab</p>', 418))
            ->withHeader('X-Test-Header', 'active');

        ob_start();
        $response->send();
        $output = ob_get_clean();

        $this->assertSame('<p>Hello DataLab</p>', $output);
        $this->assertSame(418, http_response_code());
    }

    public function testRedirectPreservesQueryStringAndChainsWithHeader(): void
    {
        $response = Response::redirect('/verify?token=abc#done')
            ->withHeader('Cache-Control', 'no-store');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([
            'Location'      => '/verify?token=abc#done',
            'Cache-Control' => 'no-store',
        ], $response->getHeaders());
    }
}
