<?php
/**
 * @var \App\Models\Course[]                          $courses
 * @var string[]                                      $errors
 * @var string|null                                   $success
 * @var string                                        $title
 * @var array{id?: int, email: string, role?: int}|null $user
 * @var string                                        $currentPath
 */

use App\View\Alert;
use App\View\Card;
use App\View\Head;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Tag;

$children = [
    new Head('Mes cours'),
];

if ($success !== null) {
    $children[] = new Alert([$success], 'success');
}
$children[] = new Alert($errors);

$children[] = new Card([
    new Link('Nouveau cours', '/professor/courses/new', 'btn btn-primary'),
], 'card-actions');

$listSection = [
    new Head('Cours enregistrés (' . count($courses) . ')', 2),
];

if ($courses === []) {
    $listSection[] = new Paragraph(['Aucun cours créé pour le moment.'], 'members-empty');
} else {
    $rows = [];
    foreach ($courses as $course) {
        $rows[] = new Tag('tr', [
            new Tag('td', [$course->title], 'member-login'),
            new Tag('td', [$course->description ?? '—']),
            new Tag('td', [
                new Link('Modifier', '/professor/courses/edit?id=' . $course->id, 'btn btn-secondary btn-sm'),
            ]),
        ]);
    }

    $listSection[] = new Tag('table', [
        new Tag('thead', [
            new Tag('tr', [
                new Tag('th', ['Titre'], '', ['scope' => 'col']),
                new Tag('th', ['Description'], '', ['scope' => 'col']),
                new Tag('th', ['Action'], '', ['scope' => 'col']),
            ]),
        ]),
        new Tag('tbody', $rows),
    ], 'members-table');
}

$children[] = new Tag('section', $listSection, 'account-section');

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);
