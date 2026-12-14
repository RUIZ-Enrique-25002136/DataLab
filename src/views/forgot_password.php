<?php
/** @var bool $success */
/** @var string[] $errors */
/** @var bool $isTokenValid */
/** @var string $token */
/**
 * @var string $title
 * @var array{id: int, email: string}|null $user
 * @var string $currentPath
 */

use App\View\Input;
use App\View\Form;
use App\View\Layout;
use App\View\Paragraph;
use App\View\Alert;
use App\View\Button;

$child = new Alert($errors);

if ($success) {
    return new Layout($title, $user , [
        new Paragraph(["Si cet email existe, un lien vient d'être envoyé"]),
        $child,
    ], $currentPath);
} else {
    return new Layout($title, $user, [new Form("post", "/forgot-password",[
        new Input("email", "Email", "email",),
        new Button("Envoyer le lien", "", "")]),
        $child,
    ], $currentPath);
}
