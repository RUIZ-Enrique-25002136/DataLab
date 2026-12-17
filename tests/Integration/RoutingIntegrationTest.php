<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AdminGroupController;
use App\Controller\AuthController;
use App\Controller\HomeController;
use App\Controller\MemberController;
use App\Controller\PasswordController;
use App\Core\Csrf;
use App\Core\Request;
use App\Core\Router;
use App\Models\GroupRepository;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DatabaseTestHelper;

final class RoutingIntegrationTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $repo;
    private GroupRepository $groups;

    /** @var array<int, array<int, mixed>> */
    private array $routes;

    protected function setUp(): void
    {
        DatabaseTestHelper::resetGlobals();
        $this->pdo = DatabaseTestHelper::createSqlitePdo();
        $this->repo = new UserRepository($this->pdo);
        $this->groups = new GroupRepository($this->pdo);
        $this->routes = require dirname(__DIR__, 2) . '/config/routes.php';
    }

    protected function tearDown(): void
    {
        DatabaseTestHelper::resetGlobals();
    }

    private function makeRouter(string $currentPath = '/'): Router
    {
        $view = DatabaseTestHelper::createView([
            'user'        => $_SESSION['user'] ?? null,
            'currentPath' => $currentPath,
        ]);

        return new Router($this->routes, [
            HomeController::class       => fn() => new HomeController($view),
            AuthController::class       => fn() => new AuthController($this->repo, $view),
            PasswordController::class   => fn() => new PasswordController($this->repo, $view),
            AccountController::class    => fn() => new AccountController($this->repo, $view),
            MemberController::class     => fn() => new MemberController($this->repo, $view),
            AdminController::class      => fn() => new AdminController($this->repo, $view),
            AdminGroupController::class => fn() => new AdminGroupController($this->repo, $this->groups, $view),
        ], $view);
    }

    public function testEveryConfiguredRoutePointsToAnExistingPublicControllerMethod(): void
    {
        $this->assertNotEmpty($this->routes);

        foreach ($this->routes as $idx => $route) {
            $this->assertContains($route[0], ['GET', 'POST'], "Méthode inattendue à l'index {$idx}");
            $this->assertIsString($route[1]);
            $this->assertStringStartsWith('/', $route[1]);
            $this->assertIsArray($route[2]);
            $this->assertCount(2, $route[2]);

            [$class, $method] = $route[2];
            $this->assertTrue(class_exists($class), "Classe contrôleur introuvable : {$class}");
            $this->assertTrue(method_exists($class, $method), "Méthode {$class}::{$method} introuvable");

            $ref = new ReflectionMethod($class, $method);
            $this->assertTrue($ref->isPublic(), "La méthode {$class}::{$method} doit être publique");
        }
    }

    public function testEveryControllerInRoutesIsWiredInPublicIndex(): void
    {
        $indexContent = file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertIsString($indexContent);

        $controllers = array_unique(array_map(fn(array $r) => $r[2][0], $this->routes));
        foreach ($controllers as $fqcn) {
            $parts = explode('\\', $fqcn);
            $shortName = end($parts);
            $this->assertStringContainsString(
                $shortName . '::class',
                $indexContent,
                "Le contrôleur {$fqcn} n'est pas enregistré dans public/index.php"
            );
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function methodNotAllowedProvider(): array
    {
        return [
            'POST /'                 => ['POST', '/', 'GET'],
            'POST /legal-notice'     => ['POST', '/legal-notice', 'GET'],
            'POST /verify'           => ['POST', '/verify', 'GET'],
            'POST /members'          => ['POST', '/members', 'GET'],
            'POST /sitemap'          => ['POST', '/sitemap', 'GET'],
            'GET /account/password'  => ['GET', '/account/password', 'POST'],
            'GET /account/delete'    => ['GET', '/account/delete', 'POST'],
            'DELETE /login'            => ['DELETE', '/login', 'GET, POST'],
            'PUT /register'            => ['PUT', '/register', 'GET, POST'],
            'PATCH /adminRole'         => ['PATCH', '/adminRole', 'GET, POST'],
            'DELETE /admin/users/new'  => ['DELETE', '/admin/users/new', 'POST, GET'],
            'GET /admin/users/resend'  => ['GET', '/admin/users/resend', 'POST'],
            'PUT /activate'            => ['PUT', '/activate', 'GET, POST'],
            'HEAD /'                   => ['HEAD', '/', 'GET'],
            'DELETE /logout'           => ['DELETE', '/logout', 'GET, POST'],
            'PUT /forgot-password'     => ['PUT', '/forgot-password', 'GET, POST'],
            'PATCH /reset-password'    => ['PATCH', '/reset-password', 'GET, POST'],
            'DELETE /account'          => ['DELETE', '/account', 'GET, POST'],
            'POST /admin/groups'       => ['POST', '/admin/groups', 'GET'],
            'DELETE /admin/groups'     => ['DELETE', '/admin/groups', 'GET'],
            'GET /admin/groups/create' => ['GET', '/admin/groups/create', 'POST'],
            'GET /admin/groups/delete' => ['GET', '/admin/groups/delete', 'POST'],
            'GET /admin/groups/assign' => ['GET', '/admin/groups/assign', 'POST'],
            'GET /admin/groups/status' => ['GET', '/admin/groups/status', 'POST'],
        ];
    }

    #[DataProvider('methodNotAllowedProvider')]
    public function testDisallowedHttpMethodsReturn405WithAccurateAllowHeader(
        string $method,
        string $path,
        string $expectedAllow
    ): void {
        $response = $this->makeRouter($path)->dispatch(new Request([], [], [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI'    => $path,
        ]));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame($expectedAllow, $response->getHeaders()['Allow'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicGetRoutesProvider(): array
    {
        return [
            'home'            => ['/'],
            'legal-notice'    => ['/legal-notice'],
            'login'           => ['/login'],
            'verify'          => ['/verify'],
            'activate'        => ['/activate'],
            'forgot-password' => ['/forgot-password'],
            'reset-password'  => ['/reset-password'],
            'sitemap'         => ['/sitemap'],
        ];
    }

    #[DataProvider('publicGetRoutesProvider')]
    public function testAllPublicGetRoutesReturn200ForGuests(string $path): void
    {
        $response = $this->makeRouter($path)->dispatch(new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => $path,
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<!DOCTYPE html>', $response->getContent());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function protectedGetRoutesProvider(): array
    {
        return [
            'account'         => ['/account'],
            'members'         => ['/members'],
            'adminRole'       => ['/adminRole'],
            'admin-users-new' => ['/admin/users/new'],
            'admin-groups'    => ['/admin/groups'],
        ];
    }

    #[DataProvider('protectedGetRoutesProvider')]
    public function testAllProtectedGetRoutesRedirectGuestsToLogin(string $path): void
    {
        $response = $this->makeRouter($path)->dispatch(new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => $path,
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
    }

    public function testRoutesHaveNoDuplicateMethodPathPairsAndSitemapEntriesHaveTitles(): void
    {
        $seen = [];
        foreach ($this->routes as $idx => $route) {
            $key = $route[0] . ' ' . $route[1];
            $this->assertArrayNotHasKey($key, $seen, "Route dupliquée détectée : {$key}");
            $seen[$key] = $idx;

            if (($route[4] ?? false) === true) {
                $this->assertSame('GET', $route[0], "Une route sitemap doit être en GET : {$key}");
                $this->assertIsString($route[3] ?? null, "Titre sitemap manquant pour : {$key}");
                $this->assertNotSame('', trim((string) $route[3]), "Titre sitemap vide pour : {$key}");
            }
        }
    }

    public function testAllProtectedPostRoutesRedirectGuestsToLogin(): void
    {
        foreach ([
            '/account',
            '/account/password',
            '/account/delete',
            '/adminRole',
            '/admin/users/new',
            '/admin/users/resend',
            '/admin/groups/create',
            '/admin/groups/delete',
            '/admin/groups/assign',
            '/admin/groups/status',
        ] as $path) {
            $response = $this->makeRouter($path)->dispatch(new Request([], [], [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI'    => $path,
            ]));

            $this->assertSame(302, $response->getStatusCode(), "POST {$path} doit rediriger un visiteur");
            $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        }
    }

    public function testRegisterGetAndPostRedirectToLogin(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $response = $this->makeRouter('/register')->dispatch(new Request([], [], [
                'REQUEST_METHOD' => $method,
                'REQUEST_URI'    => '/register',
            ]));

            $this->assertSame(302, $response->getStatusCode(), "{$method} /register doit rediriger vers /login");
            $this->assertSame('/login', $response->getHeaders()['Location'] ?? null);
        }
    }

    public function testPublicHtaccessAndLayoutStaticAssetsExist(): void
    {
        $publicDir = dirname(__DIR__, 2) . '/public';
        $htaccess = file_get_contents($publicDir . '/.htaccess');
        $this->assertIsString($htaccess);
        $this->assertStringContainsString('RewriteEngine On', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ index.php [QSA,L]', $htaccess);

        foreach ([
            '/css/style.css',
            '/assets/logo.png',
            '/assets/x.svg',
            '/assets/facebook.svg',
            '/assets/instagram.svg',
        ] as $asset) {
            $this->assertFileExists($publicDir . $asset, "Ressource statique référencée manquante : {$asset}");
        }
    }

    public function testAdminGroupsIsExcludedFromSitemapAndSupportsEndToEndAdminDispatch(): void
    {
        $sitemap = $this->makeRouter('/sitemap')->dispatch(new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => '/sitemap',
        ]));
        $this->assertSame(200, $sitemap->getStatusCode());
        $this->assertStringNotContainsString('/admin/groups', $sitemap->getContent());

        // Parcours E2E via Router
        $adminId = DatabaseTestHelper::insertUser($this->pdo, 'admin@univ-amu.fr', 'adm', 'Pass1234', verified: true, role: 3);
        $stuId = DatabaseTestHelper::insertUser($this->pdo, 'stu@etu.univ-amu.fr', 'stu', 'Pass1234', verified: true, role: 1);
        $_SESSION['user'] = ['id' => $adminId, 'email' => 'admin@univ-amu.fr', 'role' => 3];
        $csrf = Csrf::token();
        $_POST['csrf'] = $csrf;

        $rGet = $this->makeRouter('/admin/groups')->dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups']));
        $this->assertSame(200, $rGet->getStatusCode());
        $this->assertStringContainsString('<a href="/admin/groups" class="nav-item active">Groupes</a>', $rGet->getContent());

        $rTd = $this->makeRouter('/admin/groups/create')->dispatch(new Request([], ['csrf' => $csrf, 'name' => 'TD1', 'type' => 'TD'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/groups/create']));
        $this->assertSame(200, $rTd->getStatusCode());
        $tdId = $this->groups->findByType('TD')[0]->id;

        $rTp = $this->makeRouter('/admin/groups/create')->dispatch(new Request([], ['csrf' => $csrf, 'name' => 'TP1A', 'type' => 'TP', 'parent_id' => (string) $tdId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/groups/create']));
        $this->assertSame(200, $rTp->getStatusCode());
        $tpId = $this->groups->findByType('TP')[0]->id;

        $rAssign = $this->makeRouter('/admin/groups/assign')->dispatch(new Request([], ['csrf' => $csrf, 'user_id' => (string) $stuId, 'group_id' => (string) $tpId], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/groups/assign']));
        $this->assertSame(200, $rAssign->getStatusCode());
        $this->assertSame([$stuId => $tpId], $this->groups->findStudentGroupMap());

        $rFin = $this->makeRouter('/admin/groups/status')->dispatch(new Request([], ['csrf' => $csrf, 'action' => 'finalize_all'], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/groups/status']));
        $this->assertSame(200, $rFin->getStatusCode());
        $this->assertSame('final', $this->groups->findById($tpId)?->status);

        // Slash final normalisé par Request::getPath()
        $rSlash = $this->makeRouter('/admin/groups')->dispatch(new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/groups/']));
        $this->assertSame(200, $rSlash->getStatusCode());

        // public/index.php partage la même instance $pdo entre UserRepository et GroupRepository
        $indexContent = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $this->assertStringContainsString('new UserRepository($pdo)', $indexContent);
        $this->assertStringContainsString('new GroupRepository($pdo)', $indexContent);
    }
}
