<?php
/**
 * @var \App\Models\User[] $members
 * @var int                $page
 * @var int                $pages
 * @var int                $total
 *
 * @var string $title
 * @var array{id: int, email: string}|null $user
 * @var string $currentPath
 */

use App\View\Card;
use App\View\Head;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Tag;

$children = [
        new Head('Membres'),
        new Paragraph(["{$total} membres inscrits."], 'members-count'),
];

if ($members === []) {
    $children[] = new Paragraph(['Aucun membre pour le moment.'], 'members-empty');
} else {
    $rows = [];
    foreach ($members as $member) {
        $date = '';
        if ($member->createdAt !== null) {
            $date = date('d/m/Y', (int) strtotime($member->createdAt));
        }

        $rows[] = new Tag('tr', [
                new Tag('td', [$member->login ?? 'Membre n°' . $member->id], 'member-login'),
                new Tag('td', [$date], 'member-date'),
        ]);
    }

    $children[] = new Tag('table', [
            new Tag('thead', [
                    new Tag('tr', [
                            new Tag('th', ['Pseudo'], '', ['scope' => 'col']),
                            new Tag('th', ['Inscrit le'], '', ['scope' => 'col']),
                    ]),
            ]),
            new Tag('tbody', $rows),
    ], 'members-table');
}

if ($pages > 1) {
    $nav = [];
    if ($page > 1) {
        $nav[] = new Link('« Précédent', '/members?page=' . ($page - 1), 'btn btn-secondary btn-sm');
    }
    $nav[] = new Tag('span', ["Page {$page} sur {$pages}"], 'pagination-info');
    if ($page < $pages) {
        $nav[] = new Link('Suivant »', '/members?page=' . ($page + 1), 'btn btn-secondary btn-sm');
    }
    $children[] = new Tag('nav', $nav, '', ['aria-label' => 'Pagination']);
}

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);