<?php
/**
 * @var \App\Models\User[] $members
 * @var int                $page
 * @var int                $pages
 * @var int                $total
 * @var string[]           $errors
 * @var bool               $success
 *
 * @var string $title
 * @var array{id: int, email: string}|null $user
 * @var string $currentPath
 */

use App\View\Alert;
use App\View\Button;
use App\View\Card;
use App\View\Form;
use App\View\Head;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Select;
use App\View\Tag;

$roles = [1 => 'Élève', 2 => 'Professeur', 3 => 'Admin'];

$children = [
        new Head('Gestion des rôles'),
        new Paragraph(["{$total} membres inscrits."], 'members-count'),
];

if ($success) {
    $children[] = new Alert(['Le rôle a été mis à jour.'], 'success');
}
$children[] = new Alert($errors);

if ($members === []) {
    $children[] = new Paragraph(['Aucun membre pour le moment.'], 'members-empty');
} else {
    $rows = [];
    foreach ($members as $member) {
        $rows[] = new Tag('tr', [
                new Tag('td', [$member->login ?? 'Membre n°' . $member->id], 'member-login'),
                new Tag('td', [$member->email]),
                new Tag('td', [
                        new Form('post', '/adminRole?page=' . $page, [
                                new Select('role', $roles, $member->role, 'Rôle de ' . ($member->login ?? $member->email)),
                                new Button('Enregistrer', 'user_id', (string) $member->id, 'submit', 'btn btn-primary btn-sm'),
                        ], 'admin-role-form'),
                ]),
        ]);
    }

    $children[] = new Tag('table', [
            new Tag('thead', [
                    new Tag('tr', [
                            new Tag('th', ['Pseudo'], '', ['scope' => 'col']),
                            new Tag('th', ['Email'], '', ['scope' => 'col']),
                            new Tag('th', ['Rôle'], '', ['scope' => 'col']),
                    ]),
            ]),
            new Tag('tbody', $rows),
    ], 'members-table');
}

if ($pages > 1) {
    $nav = [];
    if ($page > 1) {
        $nav[] = new Link('« Précédent', '/adminRole?page=' . ($page - 1), 'btn btn-secondary btn-sm');
    }
    $nav[] = new Tag('span', ["Page {$page} sur {$pages}"], 'pagination-info');
    if ($page < $pages) {
        $nav[] = new Link('Suivant »', '/adminRole?page=' . ($page + 1), 'btn btn-secondary btn-sm');
    }
    $children[] = new Tag('nav', $nav, '', ["aria-label" => "Pagination"]);
}

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);