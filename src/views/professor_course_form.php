<?php
/**
 * @var \App\Models\Course|null                       $course
 * @var array{title: string, description: string, content: string}|null $values
 * @var string[]                                      $errors
 * @var string                                        $title
 * @var array{id?: int, email: string, role?: int}|null $user
 * @var string                                        $currentPath
 */

use App\View\Alert;
use App\View\Button;
use App\View\Card;
use App\View\Form;
use App\View\Head;
use App\View\Layout;
use App\View\Link;
use App\View\Tag;

$titleValue = $values['title'] ?? ($course !== null ? $course->title : '');
$descriptionValue = $values['description'] ?? ($course !== null ? ($course->description ?? '') : '');
$contentValue = $values['content'] ?? ($course !== null ? ($course->content ?? '') : '');

$isEdit = $course !== null;
$action = $isEdit ? '/professor/courses/edit' : '/professor/courses/new';
$heading = $isEdit ? 'Modifier le cours' : 'Créer un cours';
$submitLabel = $isEdit ? 'Enregistrer les modifications' : 'Créer le cours';

$fields = [
    new Alert($errors),
];

if ($course !== null) {
    $fields[] = new Tag('input', [], '', [
        'type'  => 'hidden',
        'name'  => 'id',
        'value' => (string) $course->id,
    ]);
}

$fields[] = new Tag('p', [
    new Tag('label', ['Titre'], '', ['for' => 'course-title']),
    new Tag('br'),
    new Tag('input', [], '', [
        'type'      => 'text',
        'id'        => 'course-title',
        'name'      => 'title',
        'value'     => $titleValue,
        'required'  => 'required',
        'maxlength' => '120',
    ]),
]);

$fields[] = new Tag('p', [
    new Tag('label', ['Description'], '', ['for' => 'course-description']),
    new Tag('br'),
    new Tag('textarea', [$descriptionValue], '', [
        'id'   => 'course-description',
        'name' => 'description',
        'rows' => '3',
    ]),
]);

$fields[] = new Tag('p', [
    new Tag('label', ['Contenu'], '', ['for' => 'course-content']),
    new Tag('br'),
    new Tag('textarea', [$contentValue], '', [
        'id'   => 'course-content',
        'name' => 'content',
        'rows' => '8',
    ]),
]);

$fields[] = new Card([
    new Button($submitLabel, 'action', 'save', 'submit', 'btn btn-primary'),
    new Link('Annuler', '/professor/courses', 'btn btn-secondary'),
], 'card-actions');

return new Layout($title, $user, [
    new Card([
        new Head($heading),
        new Form('post', $action, $fields),
    ], 'card members-card'),
], $currentPath);
