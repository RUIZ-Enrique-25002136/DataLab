<?php

declare(strict_types=1);

use App\Controller\HomeController;
use App\Core\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class HomeControllerExhaustiveTest extends TestCase
{
    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    public function testIndexShowsGuestPromptAndLinksWhenLoggedOut(): void
    {
        $controller = new HomeController(DatabaseTestHelper::createView(['user' => null, 'currentPath' => '/']));
        $response = $controller->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<title>Accueil - Datalab</title>', $html);
        $this->assertStringContainsString('Vous n\'êtes pas connecté.', $html);
        $this->assertStringContainsString('href="/login"', $html);
        $this->assertStringContainsString('href="/register"', $html);
        $this->assertStringNotContainsString('action = \'/logout\'', $html);
    }

    public function testIndexShowsGreetingAndLogoutFormWhenAuthenticated(): void
    {
        $user = ['id' => 5, 'email' => 'alice@example.com'];
        $controller = new HomeController(DatabaseTestHelper::createView(['user' => $user, 'currentPath' => '/']));
        $response = $controller->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Bonjour <strong>alice@example.com</strong>, vous êtes connecté.', $html);
        $this->assertStringContainsString('Déconnexion', $html);
        $this->assertStringNotContainsString('Vous n\'êtes pas connecté.', $html);
    }

    public function testLegalNoticeContainsRequiredLegalSectionsAndMetaDescription(): void
    {
        $controller = new HomeController(DatabaseTestHelper::createView(['currentPath' => '/legal-notice']));
        $response = $controller->legalNotice(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/legal-notice']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<title>Mentions légales - Datalab</title>', $html);
        $this->assertStringContainsString('<meta name="description"', $html);
        $this->assertStringContainsString('ALWAYSDATA', $html);
        $this->assertStringContainsString('RGPD', $html);
    }

    public function testSitemapListsOnlyPubliclyFlaggedGetRoutesAndExcludesAdminAndActionRoutes(): void
    {
        $controller = new HomeController(DatabaseTestHelper::createView(['currentPath' => '/sitemap']));
        $response = $controller->sitemap(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/sitemap']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<title>Plan du site - Datalab</title>', $html);

        $expectedLinks = [
            '/',
            '/legal-notice',
            '/login',
            '/register',
            '/forgot-password',
            '/account',
            '/members',
            '/sitemap',
        ];
        foreach ($expectedLinks as $path) {
            $this->assertStringContainsString('class="sitemap-url">' . $path . '</span>', $html);
        }

        $excludedLinks = [
            '/adminRole',
            '/logout',
            '/verify',
            '/reset-password',
            '/account/password',
            '/account/delete',
        ];
        foreach ($excludedLinks as $path) {
            $this->assertStringNotContainsString('class="sitemap-url">' . $path . '</span>', $html);
        }
    }
}
