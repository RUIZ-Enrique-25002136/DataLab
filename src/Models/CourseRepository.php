<?php

namespace App\Models;
use PDO;

final class CourseRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function create(string $title, ?string $description, ?string $content, int $professorId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO `courses` (`title`, `description`, `content`, `professor_id`) 
            VALUES (:title, :description, :content, :professor_id)');
        $stmt->execute([
            'title'        => $title,
            'description'  => $description,
            'content'      => $content,
            'professor_id' => $professorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $title, ?string $description, ?string $content): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE `courses`
             SET `title` = :title, `description` = :description, `content` = :content
             WHERE `id` = :id'
        );
        return $stmt->execute([
            'id'          => $id,
            'title'       => $title,
            'description' => $description,
            'content'     => $content,
        ]);
    }

    public function findById(int $id): ?Course
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `courses` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * @return Course[]
     */
    public function findByProfessor(int $professorId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `courses` WHERE `professor_id` = :professor_id ORDER BY `title`');
        $stmt->execute(['professor_id' => $professorId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn(array $row) => $this->hydrate($row), $rows);
    }

    /**
     * @return Course[]
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `courses` ORDER BY `title`');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn(array $row) => $this->hydrate($row), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Course
    {
        return new Course(
            id: (int) $row['id'],
            title: (string) $row['title'],
            description: $row['description'] !== null ? (string) $row['description'] : null,
            content: $row['content'] !== null ? (string) $row['content'] : null,
            professorId: (int) $row['professor_id'],
            createdAt: $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }
}