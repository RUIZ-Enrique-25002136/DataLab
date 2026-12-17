<?php
/**
 * @var string[]                         $errors
 * @var string                           $success
 * @var string                           $email
 * @var int                              $selectedRole
 * @var string[]                         $allowedDomains
 * @var \App\Models\User[]               $pendingInvitations
 * @var string                           $title
 * @var array{id: int, email: string}|null $user
 * @var string                           $currentPath
 */

use App\Models\User;
use App\View\Alert;
use App\View\Button;
use App\View\Card;
use App\View\Form;
use App\View\Head;
use App\View\Input;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Select;
use App\View\Strong;
use App\View\Tag;

$children = [
    new Head('Créer un compte utilisateur'),
    new Paragraph([new Link('« Retour à mon compte', '/account', 'btn btn-secondary btn-sm')]),
];

if ($success !== '') {
    $children[] = new Alert([$success], 'success');
}
$children[] = new Alert($errors);

$children[] = new Card([
    new Head('Nouvelle invitation', 2),
    new Paragraph([
        'Domaines email autorisés : ',
        new Strong(implode(', ', $allowedDomains)),
        '.',
    ]),
    new Form('post', '/admin/users/new', [
        new Input('email', 'Adresse email universitaire', 'email', $email, [
            'placeholder' => 'prenom.nom@etu.univ-amu.fr',
        ]),
        new Paragraph([
            new Tag('label', ['Rôle'], '', ['for' => 'role']),
            new Select('role', User::ROLES, $selectedRole, 'Rôle'),
        ]),
        new Button('Envoyer l\'invitation', 'action', 'invite'),
    ]),
], 'account-section');

$pendingChildren = [new Head('Invitations en attente (' . count($pendingInvitations) . ')', 2)];
if ($pendingInvitations === []) {
    $pendingChildren[] = new Paragraph(['Aucune invitation en attente.'], 'members-empty');
} else {
    $rows = [];
    foreach ($pendingInvitations as $invite) {
        $roleLabel = User::ROLES[$invite->role] ?? 'Élève';
        $expiresLabel = '—';
        if ($invite->activationExpiresAt !== null) {
            $ts = strtotime($invite->activationExpiresAt);
            $expiresLabel = $ts !== false ? date('d/m/Y H:i', $ts) : $invite->activationExpiresAt;
        }
        $rows[] = new Tag('tr', [
            new Tag('td', [$invite->email]),
            new Tag('td', [$roleLabel]),
            new Tag('td', [$expiresLabel], 'member-date'),
            new Tag('td', [
                new Form('post', '/admin/users/resend', [
                    new Button('Renvoyer', 'user_id', (string) $invite->id, 'submit', 'btn btn-secondary btn-sm'),
                ], 'admin-role-form'),
            ]),
        ]);
    }

    $pendingChildren[] = new Tag('table', [
        new Tag('thead', [
            new Tag('tr', [
                new Tag('th', ['Email'], '', ['scope' => 'col']),
                new Tag('th', ['Rôle'], '', ['scope' => 'col']),
                new Tag('th', ['Expire le'], '', ['scope' => 'col']),
                new Tag('th', ['Action'], '', ['scope' => 'col']),
            ]),
        ]),
        new Tag('tbody', $rows),
    ], 'members-table');
}

$children[] = new Card($pendingChildren, 'account-section');

return new Layout($title, $user, [new Card($children, 'card members-card')], $currentPath);
