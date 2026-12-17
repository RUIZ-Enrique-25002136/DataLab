<?php

/**
* @var string     $content     HTML de la page, fourni par View::render()
* @var string     $title       Titre de la page
* @var string     $currentPath Chemin de la page courante
* @var array|null $user        Utilisateur connecté (id, email) ou null
* @var string $description Description de la page
*/

use App\View\Layout;

return new Layout($title, $user, [$content], $currentPath);