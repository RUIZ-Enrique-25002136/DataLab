<?php
/**
 * @var \App\Models\TeachingSession[]               $sessions
 * @var \App\Models\StudentGroup[]                  $groups
 * @var \App\Models\Promotion[]                     $promotions
 * @var array<int, int[]>                           $assignedGroups
 * @var \App\Models\StudentGroup[]                  $managedGroups
 * @var array<int, \App\Models\User[]>              $groupMembers
 * @var \App\Models\User[]                          $students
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

$promoNames = [];
foreach ($promotions as $promo) {
    $promoNames[$promo->id] = $promo->name;
}

$formatGroupLabel = function (\App\Models\StudentGroup $group) use ($promoNames): string {
    $parts = [$promoNames[$group->promotionId] ?? ''];
    if ($group->track !== null) {
        $parts[] = $group->trackLabel();
    }
    $parts[] = $group->type;
    $parts = array_filter($parts, fn(string $p) => $p !== '');

    return "{$group->name} (" . implode(' · ', $parts) . ')';
};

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
                    ' ' . $formatGroupLabel($group),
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

// -------------------------------------------------------------------------
// 3. Gestion des élèves dans les groupes liés aux séances du professeur
// -------------------------------------------------------------------------
$membersSection = [
    new Head('Élèves de mes groupes', 2),
];

if ($managedGroups === []) {
    $membersSection[] = new Paragraph([
        'Assignez d’abord au moins un groupe TD ou TP à une de vos séances pour gérer ses élèves.',
    ], 'members-empty');
} else {
    foreach ($managedGroups as $group) {
        $members = $groupMembers[$group->id] ?? [];
        $count = count($members);
        $membersSection[] = new Head($formatGroupLabel($group) . " — {$count} élève" . ($count > 1 ? 's' : ''), 3);

        $memberIds = array_map(fn($m) => $m->id, $members);
        $availableStudents = [];
        foreach ($students as $student) {
            if (!in_array($student->id, $memberIds, true)) {
                $availableStudents[$student->id] = "{$student->displayName()} ({$student->email})";
            }
        }

        if ($availableStudents !== []) {
            $firstStudentId = (int) array_key_first($availableStudents);
            $membersSection[] = new Form('post', '/professor/groups/add-student', [
                new Select('user_id', $availableStudents, $firstStudentId, 'Élève à ajouter dans ' . $group->name),
                new Button('Ajouter', 'group_id', (string) $group->id, 'submit', 'btn btn-primary btn-sm'),
            ], 'admin-role-form');
        }

        if ($members === []) {
            $membersSection[] = new Paragraph(['Aucun élève dans ce groupe.'], 'members-empty');
        } else {
            $memberRows = [];
            foreach ($members as $member) {
                $memberRows[] = new Tag('tr', [
                    new Tag('td', [$member->displayName()], 'member-login'),
                    new Tag('td', [$member->email]),
                    new Tag('td', [
                        new Form('post', '/professor/groups/remove-student', [
                            new Tag('input', [], '', ['type' => 'hidden', 'name' => 'group_id', 'value' => (string) $group->id]),
                            new Button('Retirer', 'user_id', (string) $member->id, 'submit', 'btn btn-danger btn-sm'),
                        ], 'admin-role-form'),
                    ]),
                ]);
            }

            $membersSection[] = new Tag('table', [
                new Tag('thead', [
                    new Tag('tr', [
                        new Tag('th', ['Élève'], '', ['scope' => 'col']),
                        new Tag('th', ['Email'], '', ['scope' => 'col']),
                        new Tag('th', ['Action'], '', ['scope' => 'col']),
                    ]),
                ]),
                new Tag('tbody', $memberRows),
            ], 'members-table');
        }
    }
}

$children[] = new Tag('section', $membersSection, 'account-section');

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);