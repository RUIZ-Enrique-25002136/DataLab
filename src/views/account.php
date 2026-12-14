<?php
/**
 * @var \App\Models\User $account
 * @var string[]         $errors
 * @var bool             $success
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
use App\View\Paragraph;

$children = [new Head('Mon compte')];

if ($success) {
    $children[] = new Alert(['Votre login a été modifié.'], 'success');
}
$children[] = new Alert($errors);

$children[] = new Paragraph(['Email : ' . $account->email]);
$children[] = new Paragraph(['Login : ' . ($account->login ?? 'aucun')]);
if ($account->createdAt !== null) {
    $children[] = new Paragraph([
            'Inscrit le : ' . date('d/m/Y', (int) strtotime($account->createdAt)),
    ]);
}

$children[] = new Head('Modifier mon login', 2);
$children[] = new Form('post', '/account', [
        new Input('login', 'Nouveau login', 'text', $account->login ?? '', [
                'minlength' => 3,
                'maxlength' => 30,
                'pattern'   => '[A-Za-z0-9_\-]{3,30}',
        ]),
        new Button('Enregistrer', 'action', 'update-login'),
]);

$children[] = new Head('Supprimer mon compte', 2);
$children[] = new Paragraph(['Cette action est définitive : toutes vos données seront effacées.']);
$children[] = new Form('post', '/account/delete', [
        new Input('password', 'Mot de passe pour confirmer', 'password'),
        new Button('Supprimer mon compte', 'action', 'delete', 'submit', 'btn btn-secondary'),
]);

return new Layout($title, $user, [new Card($children)], $currentPath);
