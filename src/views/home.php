<?php
/**
 * @var string $title
 * @var array{id: int, email: string}|null $user
 * @var string $currentPath
 */

use App\View\Button;
use App\View\Card;
use App\View\Form;
use App\View\Head;
use App\View\Layout;
use App\View\Link;
use App\View\Paragraph;
use App\View\Strong;

$children = [new Head('Bienvenue')];

if ($user !== null) {
    $children[] = new Paragraph(
        ['Bonjour ', new Strong($user['email']), ', vous êtes connecté.'],
        'welcome-text'
    );
    $children[] = new Form('post', '/logout', [
        new Button('Déconnexion', 'action', 'logout', 'submit', 'btn btn-secondary'),
    ], 'card-actions');
} else {
    $children[] = new Paragraph(["Vous n'êtes pas connecté."], 'welcome-text');
    $children[] = new Paragraph(['Veuillez vous identifier ou créer un compte pour accéder à votre espace.']);
    $children[] = new Card([
        new Link('Connexion', '/login', 'btn btn-primary'),
        new Link('Créer un compte', '/register', 'btn btn-secondary'),
    ], 'card-actions');
}

return new Layout($title, $user, [new Card($children, 'card welcome-card')], $currentPath);