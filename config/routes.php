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

return [
    ['GET',  '/', [HomeController::class, 'index'], 'Accueil', true],
    ['GET',  '/legal-notice', [HomeController::class, 'legalNotice'], 'Mentions légales', true],
    ['GET',  '/login', [AuthController::class, 'loginForm'], 'Connexion', true],
    ['POST', '/login', [AuthController::class, 'login']],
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
    ['GET',  '/admin/groups', [AdminGroupController::class, 'index'], 'Gestion des groupes', false],
    ['POST', '/admin/groups/create', [AdminGroupController::class, 'createGroup']],
    ['POST', '/admin/groups/delete', [AdminGroupController::class, 'deleteGroup']],
    ['POST', '/admin/groups/assign', [AdminGroupController::class, 'assignStudent']],
    ['POST', '/admin/groups/status', [AdminGroupController::class, 'updateStatus']],
    ['GET',  '/professor/sessions', [ProfessorController::class, 'index'], 'Mes séances TD / TP', false],
    ['POST', '/professor/sessions/create', [ProfessorController::class, 'createSession']],
    ['POST', '/professor/sessions/assign', [ProfessorController::class, 'assignGroups']],
    ['POST', '/professor/sessions/delete', [ProfessorController::class, 'deleteSession']],
    ['POST', '/professor/groups/add-student', [ProfessorController::class, 'addStudent']],
    ['POST', '/professor/groups/remove-student', [ProfessorController::class, 'removeStudent']],
    ['GET',  '/professor/courses', [CourseController::class, 'index'], 'Mes cours', false],
    ['GET',  '/professor/courses/new', [CourseController::class, 'create'], 'Nouveau cours', false],
    ['POST', '/professor/courses/new', [CourseController::class, 'create']],
    ['GET',  '/professor/courses/edit', [CourseController::class, 'edit'], 'Modifier un cours', false],
    ['POST', '/professor/courses/edit', [CourseController::class, 'edit']],
];
