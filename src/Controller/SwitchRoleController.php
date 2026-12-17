<?php

namespace App\Controller;

use App\Models\User;

class SwitchRoleController
{
    public function handle(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit('Méthode non autorisée.');
        }

        if (!isset($_SESSION['user']['id'], $_SESSION['user_role'])) {
            header('Location: /login');
            exit;
        }

        $requestedRole = isset($_POST['role']) ? (int) $_POST['role'] : null;
        $allowedViews = User::allowedViewsFor((int) $_SESSION['user_role']);

        if ($requestedRole === null || !in_array($requestedRole, $allowedViews, true)) {
            http_response_code(403);
            exit('Vue non autorisée.');
        }

        $_SESSION['active_role'] = $requestedRole;

        header('Location: /');
        exit;
    }
}