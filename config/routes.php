<?php

use App\Controller\AccountController;
use App\Controller\AdminController;
use App\Controller\AuthController;
use App\Controller\PasswordController;
use App\Controller\HomeController;
use App\Controller\MemberController;
use App\Controller\SwitchRoleController;

return [
    ['GET',  '/', [HomeController::class, 'index'], 'Accueil', true],
    ['GET',  '/legal-notice', [HomeController::class, 'legalNotice'], 'Mentions légales', true],
    ['GET',  '/login', [AuthController::class, 'loginForm'], 'Connexion', true],
    ['POST', '/login', [AuthController::class, 'login']],
    ['POST', '/switch-role', [SwitchRoleController::class, 'handle']],
    ['GET',  '/register', [AuthController::class, 'registerForm'], 'Inscription', false],
    ['POST', '/register', [AuthController::class, 'register']],
    ['GET',  '/logout', [AuthController::class, 'logout']],
    ['POST',  '/logout', [AuthController::class, 'logout']],
    ['GET',  '/verify', [AuthController::class, 'verify']],
    ['GET',  '/forgot-password', [PasswordController::class, 'forgot'], 'Mot de passe oublié', true],
    ['POST', '/forgot-password', [PasswordController::class, 'forgot']],
    ['GET',  '/reset-password', [PasswordController::class, 'reset']],
    ['POST', '/reset-password', [PasswordController::class, 'reset']],
    ['GET',  '/account', [AccountController::class, 'show'], 'Mon compte', true],
    ['POST', '/account', [AccountController::class, 'updateLogin']],
    ['POST', '/account/password', [AccountController::class, 'updatePassword']],
    ['POST', '/account/delete', [AccountController::class, 'delete']],
    ['GET',  '/members', [MemberController::class, 'index'], 'Membres', true],
    ['GET',  '/sitemap', [HomeController::class, 'sitemap'], 'Plan du site', true],
    ['GET',  '/adminRole', [AdminController::class, 'adminRole'], 'Admin role', false],
    ['POST', '/adminRole', [AdminController::class, 'adminRole']],
    ['POST', '/admin/users/new', [AdminController::class, 'createUser']],
    ['GET', '/admin/users/new', [AdminController::class, 'createUser'], 'Créer un compte', false],
    ['POST', '/admin/users/resend', [AdminController::class, 'resendInvitation']],
    ['GET', '/activate', [AuthController::class, 'activate'], 'Activation du compte', false],
    ['POST', '/activate', [AuthController::class, 'activate']],
];
