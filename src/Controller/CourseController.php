<?php

namespace App\Controller;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\CourseRepository;
use App\Models\User;
use App\Models\UserRepository;

class CourseController
{
    public function __construct(
        private UserRepository $users,
        private CourseRepository $courses,
        private View $view,
    ) {}

    /**
     * Affiche les cours du professeur connecté (GET /professor/courses).
     */
    public function index(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }

        return $this->renderPage($auth);
    }

        /**
     * Crée un cours (GET & POST /professor/courses/new).
     */
    public function create(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }

        if (!$request->isPost()) {
            return $this->view->render('professor_course_form', [
                'course'  => null,
                'errors'  => [],
                'title'   => 'Nouveau cours',
                'noindex' => true,
            ]);
        }

        $title = $this->readString($request, 'title');
        $description = $this->readString($request, 'description');
        $content = $this->readString($request, 'content');
        $values = [
            'title'       => $title,
            'description' => $description,
            'content'     => $content,
        ];

        if (!Csrf::check()) {
            return $this->view->render('professor_course_form', [
                'course'  => null,
                'values'  => $values,
                'errors'  => ['Session expirée, veuillez réessayer.'],
                'title'   => 'Nouveau cours',
                'noindex' => true,
            ]);
        }

        if ($title === '' || mb_strlen($title) > 120) {
            return $this->view->render('professor_course_form', [
                'course'  => null,
                'values'  => $values,
                'errors'  => ['Le titre doit contenir entre 1 et 120 caractères.'],
                'title'   => 'Nouveau cours',
                'noindex' => true,
            ]);
        }

        $this->courses->create(
            $title,
            $description !== '' ? $description : null,
            $content !== '' ? $content : null,
            $auth->id,
        );

        return Response::redirect('/professor/courses');
    }

    /**
     * Modifie un cours existant (GET & POST /professor/courses/edit).
     */
    public function edit(Request $request): Response
    {
        $auth = $this->requireProfessor();
        if ($auth instanceof Response) {
            return $auth;
        }

        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return Response::redirect('/professor/courses');
        }

        $course = $this->courses->findById($id);
        if ($course === null || ($course->professorId !== $auth->id && !$auth->isAdmin())) {
            return Response::redirect('/professor/courses');
        }

        if (!$request->isPost()) {
            return $this->view->render('professor_course_form', [
                'course'  => $course,
                'errors'  => [],
                'title'   => 'Modifier un cours',
                'noindex' => true,
            ]);
        }

        $title = $this->readString($request, 'title');
        $description = $this->readString($request, 'description');
        $content = $this->readString($request, 'content');
        $values = [
            'title'       => $title,
            'description' => $description,
            'content'     => $content,
        ];

        if (!Csrf::check()) {
            return $this->view->render('professor_course_form', [
                'course'  => $course,
                'values'  => $values,
                'errors'  => ['Session expirée, veuillez réessayer.'],
                'title'   => 'Modifier un cours',
                'noindex' => true,
            ]);
        }

        if ($title === '' || mb_strlen($title) > 120) {
            return $this->view->render('professor_course_form', [
                'course'  => $course,
                'values'  => $values,
                'errors'  => ['Le titre doit contenir entre 1 et 120 caractères.'],
                'title'   => 'Modifier un cours',
                'noindex' => true,
            ]);
        }

        $this->courses->update(
            $course->id,
            $title,
            $description !== '' ? $description : null,
            $content !== '' ? $content : null,
        );

        return Response::redirect('/professor/courses');
    }

    /**
     * Charge la liste des cours puis rend `professor_courses`.
     *
     * @param string[] $errors
     */
    private function renderPage(User $user, array $errors = [], ?string $success = null): Response
    {
        $courses = $user->isAdmin()
            ? $this->courses->findAll()
            : $this->courses->findByProfessor($user->id);

        return $this->view->render('professor_courses', [
            'courses' => $courses,
            'errors'  => $errors,
            'success' => $success,
            'title'   => 'Mes cours',
            'noindex' => true,
        ]);
    }

    private function requireProfessor(): User|Response
    {
        $id = $_SESSION['user']['id'] ?? null;
        $user = $id === null ? null : $this->users->findById((int) $id);

        if ($user === null || !$user->verified) {
            return Response::redirect('/login');
        }
        if ($user->role !== User::ROLE_TEACHER && !$user->isAdmin()) {
            return Response::redirect('/');
        }

        return $user;
    }

    private function readString(Request $request, string $key): string
    {
        $value = $request->get($key, '');

        return is_string($value) ? trim($value) : '';
    }
}