<?php
/**
 * @var \App\Models\TeachingSession[]               $sessions
 * @var \App\Models\StudentGroup[]                  $groups
 * @var array<int, int[]>                           $assignedGroups
 * @var string[]                                    $errors
 * @var string|null                                 $success
 * @var string                                      $title
 * @var array{id?: int, email: string, role?: int}|null $user
 * @var string                                      $currentPath
 */

use App\View\Alert;
use App\View\Button;
use App\View\Card;
use App\View\Form;
use App\View\Head;
use App\View\Input;
use App\View\Layout;
use App\View\Paragraph;
use App\View\Tag;

$children = [
    new Head('Mes séances TD / TP'),
];

if ($success !== null) {
    $children[] = new Alert([$success], 'success');
}
$children[] = new Alert($errors);

// -------------------------------------------------------------------------
// 1. Formulaire de création d'une séance TD ou TP
// -------------------------------------------------------------------------
$createForm = new Form('post', '/professor/sessions/create', [
    new Input('title', 'Titre de la séance (ex. TP1 - Requêtes SELECT)'),
    new Tag('p', [
        new Tag('label', ['Type de séance'], '', ['for' => 'session-type']),
        new Tag('br'),
        new Tag('select', [
            new Tag('option', ['TD'], '', ['value' => 'TD']),
            new Tag('option', ['TP'], '', ['value' => 'TP']),
        ], '', ['name' => 'type', 'id' => 'session-type']),
    ]),
    new Button('Créer la séance', 'action', 'create', 'submit', 'btn btn-primary btn-sm'),
]);

$children[] = new Tag('section', [
    new Head('Créer un TD ou un TP', 2),
    $createForm,
], 'account-section');

// -------------------------------------------------------------------------
// 2. Liste des séances + assignation des groupes TD/TP
// -------------------------------------------------------------------------
$listSection = [
    new Head('Séances enregistrées (' . count($sessions) . ')', 2),
];

if ($sessions === []) {
    $listSection[] = new Paragraph(['Aucune séance créée pour le moment.'], 'members-empty');
} else {
    $rows = [];
    foreach ($sessions as $session) {
        $currentIds = $assignedGroups[$session->id] ?? [];

        if ($groups === []) {
            $assignCell = new Paragraph(['Aucun groupe disponible (demander à un admin).']);
        } else {
            $checkboxes = [];
            foreach ($groups as $group) {
                $attrs = [
                    'type'  => 'checkbox',
                    'name'  => 'group_ids[]',
                    'value' => (string) $group->id,
                ];
                if (in_array($group->id, $currentIds, true)) {
                    $attrs['checked'] = 'checked';
                }

                $checkboxes[] = new Tag('label', [
                    new Tag('input', [], '', $attrs),
                    " {$group->name} ({$group->type})",
                ], '', ['style' => 'display: inline-block; margin-right: 0.75rem;']);
            }

            $checkboxes[] = new Button('Enregistrer', 'session_id', (string) $session->id, 'submit', 'btn btn-primary btn-sm');
            $assignCell = new Form('post', '/professor/sessions/assign', $checkboxes, 'admin-role-form');
        }

        $rows[] = new Tag('tr', [
            new Tag('td', [$session->title], 'member-login'),
            new Tag('td', [$session->type]),
            new Tag('td', [$assignCell]),
            new Tag('td', [
                new Form('post', '/professor/sessions/delete', [
                    new Button('Supprimer', 'session_id', (string) $session->id, 'submit', 'btn btn-danger btn-sm'),
                ], 'admin-role-form'),
            ]),
        ]);
    }

    $listSection[] = new Tag('table', [
        new Tag('thead', [
            new Tag('tr', [
                new Tag('th', ['Séance'], '', ['scope' => 'col']),
                new Tag('th', ['Type'], '', ['scope' => 'col']),
                new Tag('th', ['Groupes assignés'], '', ['scope' => 'col']),
                new Tag('th', ['Action'], '', ['scope' => 'col']),
            ]),
        ]),
        new Tag('tbody', $rows),
    ], 'members-table');
}

$children[] = new Tag('section', $listSection, 'account-section');

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);