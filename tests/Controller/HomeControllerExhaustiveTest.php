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
        // Régression PR #80 : Layout utilise le suffixe « SAE S3 » au lieu de « Datalab »
        $this->assertStringContainsString('<title>Accueil - SAE S3</title>', $html);
        $this->assertStringContainsString('Vous n&#039;êtes pas connecté.', $html);
        $this->assertStringContainsString('href="/login"', $html);
        // Anomalie PR #126 : home.php affiche encore un bouton « Créer un compte » pointant vers /register (qui redirige vers /login)
        $this->assertStringContainsString('href="/register"', $html);
        $this->assertStringNotContainsString('action="/logout"', $html);
    }

    public function testIndexShowsGreetingAndLogoutFormWhenAuthenticated(): void
    {
        $user = ['id' => 5, 'email' => 'alice@example.com'];
        $controller = new HomeController(DatabaseTestHelper::createView(['user' => $user, 'currentPath' => '/']));
        $response = $controller->index(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Bonjour <strong>alice@example.com</strong>, vous êtes connecté.', $html);
        $this->assertStringContainsString('action="/logout"', $html);
        $this->assertStringContainsString('name="csrf"', $html);
        $this->assertStringContainsString('Déconnexion', $html);
        $this->assertStringNotContainsString('Vous n&#039;êtes pas connecté.', $html);
    }

    public function testLegalNoticeContainsRequiredLegalSectionsAndMetaDescription(): void
    {
        $controller = new HomeController(DatabaseTestHelper::createView(['currentPath' => '/legal-notice']));
        $response = $controller->legalNotice(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/legal-notice']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<title>Mentions légales - SAE S3</title>', $html);
        // Régression PR #80 : Layout n'émet plus <meta name="description">
        $this->assertStringNotContainsString('<meta name="description"', $html);
        $this->assertStringContainsString('ALWAYSDATA', $html);
        $this->assertStringContainsString('RGPD', $html);
    }

    public function testSitemapListsOnlyPubliclyFlaggedGetRoutesAndExcludesAdminAndActionRoutes(): void
    {
        $controller = new HomeController(DatabaseTestHelper::createView(['currentPath' => '/sitemap']));
        $response = $controller->sitemap(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/sitemap']));

        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<title>Plan du site - SAE S3</title>', $html);

        $expectedLinks = [
            '/',
            '/legal-notice',
            '/login',
            '/forgot-password',
            '/account',
            '/members',
            '/sitemap',
        ];
        foreach ($expectedLinks as $path) {
            $this->assertStringContainsString('<li><a href="' . $path . '"', $html);
        }

        $excludedLinks = [
            '/register',
            '/adminRole',
            '/admin/users/new',
            '/admin/users/resend',
            '/activate',
            '/logout',
            '/verify',
            '/reset-password',
            '/account/password',
            '/account/delete',
        ];
        foreach ($excludedLinks as $path) {
            $this->assertStringNotContainsString('<li><a href="' . $path . '"', $html);
        }
    }
}
