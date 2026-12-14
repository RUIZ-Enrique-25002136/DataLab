<?php

declare(strict_types=1);

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AuthController;
use App\Controller\HomeController;
use App\Controller\MemberController;
use App\Controller\PasswordController;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\View;
use App\Models\User;
use App\Models\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutoloadTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function knownAppClassesProvider(): array
    {
        return [
            'Core\\Csrf'                    => [Csrf::class],
            'Core\\Database'                => [Database::class],
            'Core\\Env'                     => [Env::class],
            'Core\\Request'                 => [Request::class],
            'Core\\Response'                => [Response::class],
            'Core\\Router'                  => [Router::class],
            'Core\\View'                    => [View::class],
            'Models\\User'                  => [User::class],
            'Models\\UserRepository'        => [UserRepository::class],
            'Controller\\HomeController'    => [HomeController::class],
            'Controller\\AuthController'    => [AuthController::class],
            'Controller\\PasswordController' => [PasswordController::class],
            'Controller\\AccountController' => [AccountController::class],
            'Controller\\MemberController'  => [MemberController::class],
            'Controller\\AdminController'   => [AdminController::class],
        ];
    }

    /**
     * @param class-string $className
     */
    #[DataProvider('knownAppClassesProvider')]
    public function testAutoloadsKnownApplicationClasses(string $className): void
    {
        $this->assertTrue(class_exists($className));
    }

    public function testIgnoresUnknownAppNamespaceClassWithoutError(): void
    {
        $this->assertFalse(class_exists('App\\DoesNotExist\\PhantomClass'));
    }

    public function testIgnoresNonAppPrefixNamespaceWithoutError(): void
    {
        $this->assertFalse(class_exists('OtherVendor\\Package\\MissingClass'));
    }

    public function testIgnoresGlobalUnprefixedUnknownClass(): void
    {
        $this->assertFalse(class_exists('CompletelyUnknownGlobalClass_XYZ'));
    }
}
