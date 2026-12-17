<?php
/**
 * @var \App\Models\StudentGroup[]                  $groups
 * @var \App\Models\StudentGroup[]                  $tdGroups
 * @var \App\Models\Promotion[]                     $promotions
 * @var array<int, int>                             $memberCounts
 * @var \App\Models\User[]                          $students
 * @var array<int, int>                             $studentGroupMap
 * @var string[]                                    $errors
 * @var string|null                                 $success
 * @var string                                      $title
 * @var array{id?: int, email: string, role?: int}|null $user
 * @var string                                      $currentPath
 */

use App\Models\StudentGroup;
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
$promoOptions = [];
foreach ($promotions as $promo) {
    $promoNames[$promo->id] = $promo->name;
    $promoOptions[$promo->id] = $promo->name;
}
$firstPromoId = $promoOptions !== [] ? (int) array_key_first($promoOptions) : 0;

// Index rapide [td_id => td_name] et libellé détaillé pour le sélecteur de TD parent
$tdNames = [];
$tdOptions = [0 => '— Aucun (si TD) —'];
foreach ($tdGroups as $td) {
    $tdNames[$td->id] = $td->name;
    $promoLabel = $promoNames[$td->promotionId] ?? '';
    $tdOptions[$td->id] = "{$td->name} ({$promoLabel} · {$td->trackLabel()})";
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
    new Input('name', 'Nom du groupe (ex. TD1, GA1, GA1-TP1)'),
    new Tag('p', [
        new Tag('label', ['Promotion (si TD)'], '', ['for' => 'promotion-id']),
        new Tag('br'),
        new Select('promotion_id', $promoOptions, $firstPromoId, 'Promotion'),
    ]),
    new Tag('p', [
        new Tag('label', ['Option (à partir de la 2ème année, si TD)'], '', ['for' => 'group-track']),
        new Tag('br'),
        new Tag('select', [
            new Tag('option', ['Tronc commun (1ère année)'], '', ['value' => '']),
            new Tag('option', [StudentGroup::TRACKS[StudentGroup::TRACK_CRYPTO]], '', ['value' => StudentGroup::TRACK_CRYPTO]),
            new Tag('option', [StudentGroup::TRACKS[StudentGroup::TRACK_DEV]], '', ['value' => StudentGroup::TRACK_DEV]),
        ], '', ['name' => 'track', 'id' => 'group-track']),
    ]),
    new Tag('p', [
        new Tag('label', ['Type de groupe'], '', ['for' => 'group-type']),
        new Tag('br'),
        new Tag('select', [
            new Tag('option', ['TD'], '', ['value' => 'TD']),
            new Tag('option', ['TP'], '', ['value' => 'TP']),
        ], '', ['name' => 'type', 'id' => 'group-type']),
    ]),
    new Tag('p', [
        new Tag('label', ['TD parent (obligatoire pour un TP — hérite de sa promo et option)'], '', ['for' => 'parent-id']),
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

        $promoLabel = $promoNames[$group->promotionId] ?? '—';

        $groupRows[] = new Tag('tr', [
            new Tag('td', [$group->name], 'member-login'),
            new Tag('td', [$promoLabel]),
            new Tag('td', [$group->trackLabel()]),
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
                new Tag('th', ['Promo'], '', ['scope' => 'col']),
                new Tag('th', ['Option'], '', ['scope' => 'col']),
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
        $promoLabel = $promoNames[$group->promotionId] ?? '';
        $parts = array_filter([$promoLabel, $group->track !== null ? $group->trackLabel() : null]);
        $suffix = ($group->type === 'TP' && $group->parent_id !== null && isset($tdNames[$group->parent_id]))
            ? "TP - {$tdNames[$group->parent_id]}"
            : $group->type;
        $meta = $parts !== [] ? implode(' · ', $parts) . " · {$suffix}" : $suffix;
        $groupOptions[$group->id] = "{$group->name} ({$meta})";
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