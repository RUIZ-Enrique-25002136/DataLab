<?php
/**
 * @var \App\Models\User $account
 * @var string[]         $errors
 * @var bool             $success
 * @var bool             $passwordSuccess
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
use App\View\Input;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Tag;

$roles = [1 => 'Élève', 2 => 'Professeur', 3 => 'Admin'];

$lines = [
    'Email'  => $account->email,
    'Pseudo' => $account->login ?? 'aucun',
];
if (isset($roles[$account->role])) {
    $lines['Rôle'] = $roles[$account->role];
}
if ($account->createdAt !== null) {
    $lines['Inscrit le'] = date('d/m/Y', (int) strtotime($account->createdAt));
}

$info = [];
foreach ($lines as $label => $value) {
    $info[] = new Card([
        new Tag('span', [$label], 'account-info-label'),
        new Tag('span', [$value], 'account-info-value'),
    ], 'account-info-row');
}
$children = [new Head('Mon compte')];

if ($success) {
    $children[] = new Alert(['Votre Pseudo a été modifié.'], 'success');
}
if (!empty($passwordSuccess)) {
    $children[] = new Alert(['Votre mot de passe a été modifié.'], 'success');
}
$children[] = new Alert($errors);

$children[] = new Card($info, 'account-info');

if ($account->role == 3) {
    $children[] = new Card([
            new Head('Administration', 2),
            new Paragraph([new Link('Gérer les rôles des membres', '/adminRole', 'btn btn-secondary')]),
            new Paragraph([new Link('Créer un compte', '/admin/users/new', 'btn btn-primary')]),
    ], 'account-section');
}

$children[] = new Card([
        new Head('Modifier mon Pseudo', 2),
        new Form('post', '/account', [
                new Input('login', 'Nouveau Pseudo', 'text', $account->login ?? '', [
                        'minlength' => 3,
                        'maxlength' => 30,
                        'pattern'   => '[A-Za-z0-9_\-]{3,30}',
                ]),
                new Button('Enregistrer', 'action', 'update-login'),
        ]),
], 'account-section');

$children[] = new Card([
        new Head('Modifier mon mot de passe', 2),
        new Form('post', '/account/password', [
                new Input('current_password', 'Mot de passe actuel', 'password'),
                new Input('new_password', 'Nouveau mot de passe', 'password', '', ['minlength' => 8]),
                new Input('password_confirmation', 'Confirmer le nouveau mot de passe', 'password', '', ['minlength' => 8]),
                new Button('Changer le mot de passe', 'action', 'update-password'),
        ]),
], 'account-section');

$children[] = new Card([
        new Head('Supprimer mon compte', 2),
        new Paragraph(['Cette action est définitive : toutes vos données seront effacées.'], 'account-danger-text'),
        new Form('post', '/account/delete', [
                new Input('password', 'Mot de passe pour confirmer', 'password'),
                new Button('Supprimer mon compte', 'action', 'delete', 'submit', 'btn btn-danger'),
        ]),
], 'account-section account-danger');

return new Layout($title, $user, [new Card($children, 'card account-card')], $currentPath);