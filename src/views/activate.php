<?php
/**
 * @var string[]                         $errors
 * @var bool                             $success
 * @var bool                             $isTokenValid
 * @var string                           $email
 * @var string                           $token
 * @var string                           $login
 * @var string                           $title
 * @var array{id: int, email: string}|null $user
 * @var string                           $currentPath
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
use App\View\Strong;

$children = [new Head('Activation du compte')];

if ($success) {
    $children[] = new Alert(['Votre compte est activé. Vous pouvez maintenant vous connecter.'], 'success');
    $children[] = new Paragraph([new Link('Se connecter', '/login', 'btn btn-primary')]);
} elseif ($isTokenValid) {
    $children[] = new Alert($errors);
    $children[] = new Paragraph([
        'Choisissez votre pseudo et votre mot de passe pour activer le compte ',
        new Strong($email),
        '.',
    ]);
    $children[] = new Form('post', '/activate', [
        new Input('token', '', 'hidden', $token),
        new Input('login', 'Pseudo', 'text', $login, [
            'minlength' => 3,
            'maxlength' => 30,
            'pattern'   => '[A-Za-z0-9_\-]{3,30}',
        ]),
        new Input('password', 'Mot de passe (8 caractères minimum)', 'password', '', ['minlength' => 8]),
        new Input('confirmation', 'Confirmer le mot de passe', 'password', '', ['minlength' => 8]),
        new Button('Activer mon compte', 'action', 'activate'),
    ]);
} else {
    $children[] = new Alert(['Lien d\'activation invalide ou expiré.']);
    $children[] = new Paragraph([new Link('Retour à la connexion', '/login', 'btn btn-secondary')]);
}

return new Layout($title, $user, [new Card($children, 'card account-card')], $currentPath);
