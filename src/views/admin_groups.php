<?php
/**
 * @var \App\Models\StudentGroup[]                  $groups
 * @var \App\Models\StudentGroup[]                  $tdGroups
 * @var array<int, int>                             $memberCounts
 * @var \App\Models\User[]                          $students
 * @var array<int, int>                             $studentGroupMap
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
use App\View\Select;
use App\View\Tag;

// Index rapide [td_id => td_name] pour afficher le TD parent d'un TP
$tdNames = [];
$tdOptions = [0 => '— Aucun (si TD) —'];
foreach ($tdGroups as $td) {
    $tdNames[$td->id] = $td->name;
    $tdOptions[$td->id] = $td->name;
}

$children = [
    new Head('Gestion des groupes'),
];

if ($success !== null) {
    $children[] = new Alert([$success], 'success');
}
$children[] = new Alert($errors);

// -------------------------------------------------------------------------
// 1. Formulaire de création d'un groupe (TD / TP)
// -------------------------------------------------------------------------
$createForm = new Form('post', '/admin/groups/create', [
    new Input('name', 'Nom du groupe (ex. TD1, TP1A)'),
    new Tag('p', [
        new Tag('label', ['Type de groupe'], '', ['for' => 'group-type']),
        new Tag('br'),
        new Tag('select', [
            new Tag('option', ['TD'], '', ['value' => 'TD']),
            new Tag('option', ['TP'], '', ['value' => 'TP']),
        ], '', ['name' => 'type', 'id' => 'group-type']),
    ]),
    new Tag('p', [
        new Tag('label', ['TD parent (obligatoire pour un TP)'], '', ['for' => 'parent-id']),
        new Tag('br'),
        new Select('parent_id', $tdOptions, 0, 'TD parent'),
    ]),
    new Button('Créer le groupe', 'action', 'create', 'submit', 'btn btn-primary btn-sm'),
]);

$children[] = new Tag('section', [
    new Head('Créer un groupe', 2),
    $createForm,
], 'account-section');

// -------------------------------------------------------------------------
// 2. Liste des groupes existants + bouton "Tout passer en définitif"
// -------------------------------------------------------------------------
$groupSection = [
    new Head('Groupes existants (' . count($groups) . ')', 2),
];

if ($groups === []) {
    $groupSection[] = new Paragraph(['Aucun groupe créé pour le moment.'], 'members-empty');
} else {
    $groupSection[] = new Form('post', '/admin/groups/status', [
        new Button('Passer tous les groupes en définitif', 'action', 'finalize_all', 'submit', 'btn btn-secondary btn-sm'),
    ]);

    $groupRows = [];
    foreach ($groups as $group) {
        $count = $memberCounts[$group->id] ?? 0;
        $statusLabel = $group->status === 'final' ? 'Définitif' : 'Provisoire';
        $nextStatus = $group->status === 'final' ? 'provisional' : 'final';
        $nextLabel = $group->status === 'final' ? 'Repasser provisoire' : 'Passer définitif';
        $parentLabel = $group->parent_id !== null ? ($tdNames[$group->parent_id] ?? '—') : '—';

        $groupRows[] = new Tag('tr', [
            new Tag('td', [$group->name], 'member-login'),
            new Tag('td', [$group->type]),
            new Tag('td', [$parentLabel]),
            new Tag('td', [$statusLabel]),
            new Tag('td', [(string) $count]),
            new Tag('td', [
                new Form('post', '/admin/groups/status', [
                    new Tag('input', [], '', ['type' => 'hidden', 'name' => 'status', 'value' => $nextStatus]),
                    new Button($nextLabel, 'group_id', (string) $group->id, 'submit', 'btn btn-secondary btn-sm'),
                ], 'admin-role-form'),
                new Form('post', '/admin/groups/delete', [
                    new Button('Supprimer', 'group_id', (string) $group->id, 'submit', 'btn btn-danger btn-sm'),
                ], 'admin-role-form'),
            ]),
        ]);
    }

    $groupSection[] = new Tag('table', [
        new Tag('thead', [
            new Tag('tr', [
                new Tag('th', ['Nom'], '', ['scope' => 'col']),
                new Tag('th', ['Type'], '', ['scope' => 'col']),
                new Tag('th', ['TD parent'], '', ['scope' => 'col']),
                new Tag('th', ['Statut'], '', ['scope' => 'col']),
                new Tag('th', ['Effectif'], '', ['scope' => 'col']),
                new Tag('th', ['Actions'], '', ['scope' => 'col']),
            ]),
        ]),
        new Tag('tbody', $groupRows),
    ], 'members-table');
}

$children[] = new Tag('section', $groupSection, 'account-section');

// -------------------------------------------------------------------------
// 3. Affectation des élèves aux groupes
// -------------------------------------------------------------------------
$studentSection = [
    new Head('Assigner les élèves (' . count($students) . ')', 2),
];

if ($students === []) {
    $studentSection[] = new Paragraph(['Aucun élève vérifié pour le moment.'], 'members-empty');
} else {
    $groupOptions = [0 => 'Aucun groupe'];
    foreach ($groups as $group) {
        $suffix = ($group->type === 'TP' && $group->parent_id !== null && isset($tdNames[$group->parent_id]))
            ? "TP - {$tdNames[$group->parent_id]}"
            : $group->type;
        $groupOptions[$group->id] = "{$group->name} ({$suffix})";
    }

    $studentRows = [];
    foreach ($students as $student) {
        $currentGroupId = $studentGroupMap[$student->id] ?? 0;
        $studentRows[] = new Tag('tr', [
            new Tag('td', [$student->displayName()], 'member-login'),
            new Tag('td', [$student->email]),
            new Tag('td', [
                new Form('post', '/admin/groups/assign', [
                    new Select('group_id', $groupOptions, $currentGroupId, 'Groupe de ' . $student->displayName()),
                    new Button('Enregistrer', 'user_id', (string) $student->id, 'submit', 'btn btn-primary btn-sm'),
                ], 'admin-role-form'),
            ]),
        ]);
    }

    $studentSection[] = new Tag('table', [
        new Tag('thead', [
            new Tag('tr', [
                new Tag('th', ['Élève'], '', ['scope' => 'col']),
                new Tag('th', ['Email'], '', ['scope' => 'col']),
                new Tag('th', ['Groupe'], '', ['scope' => 'col']),
            ]),
        ]),
        new Tag('tbody', $studentRows),
    ], 'members-table');
}

$children[] = new Tag('section', $studentSection, 'account-section');

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);