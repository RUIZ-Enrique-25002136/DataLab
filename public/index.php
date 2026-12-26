<?php

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AdminGroupController;
use App\Controller\AuthController;
use App\Controller\CourseController;
use App\Controller\PasswordController;
use App\Controller\HomeController;
use App\Controller\MemberController;
use App\Controller\ProfessorController;
use App\Models\CourseRepository;
use App\Models\GroupRepository;
use App\Models\TeachingSessionRepository;
use App\Models\UserRepository;
use App\Core\Database;
use App\Core\Env;
use App\Core\View;
use App\Core\Router;
use App\Core\Request;


if (PHP_SAPI == 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

$root = dirname(__DIR__);
require $root . '/autoload.php';
Env::charger($root . '/.env');
session_start();

$request = Request::createFromGlobals();
$pdo = Database::connexion();
$users = new UserRepository($pdo);
$groups = new GroupRepository($pdo);
$sessions = new TeachingSessionRepository($pdo);
$courses = new CourseRepository($pdo);
$view = new View($root . '/src/views', [
    'user'        => $_SESSION['user'] ?? null,
    'currentPath' => $request->getPath(),
]);


$factories = [
    HomeController::class       => fn() => new HomeController($view),
    AuthController::class       => fn() => new AuthController($users, $view),
    PasswordController::class   => fn() => new PasswordController($users, $view),
    AccountController::class    => fn() => new AccountController($users, $view),
    MemberController::class     => fn() => new MemberController($users, $view),
    AdminController::class      => fn() => new AdminController($users, $view),
    AdminGroupController::class => fn() => new AdminGroupController($users, $groups, $view),
    ProfessorController::class  => fn() => new ProfessorController($users, $groups, $sessions, $view),
    CourseController::class     => fn() => new CourseController($users, $courses, $view),
];
$router = new Router(require $root . '/config/routes.php', $factories, $view);
$router->dispatch($request)->send();



