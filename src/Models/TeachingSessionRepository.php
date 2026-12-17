<?php

namespace App\Models;
use PDO;
use PDOException;
/**
 * Accès aux tables `teaching_sessions` et `session_groups`.
 */
final class TeachingSessionRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function create(string $title, string $type, int $professorId): int
    {
        $request = $this->pdo->prepare(
            'INSERT INTO `teaching_sessions` (`title`, `type`, `professor_id`)
             VALUES (:title, :type, :professor_id)'
        );
        $request->execute([
            'title'        => $title,
            'type'         => $type,
            'professor_id' => $professorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return TeachingSession[]
     */
    public function findByProfessor(int $prof): array
    {
        $request = $this->pdo->prepare('SELECT * FROM `teaching_sessions` WHERE `professor_id` = :prof ORDER BY `title`');
        $request->execute(['prof' => $prof]);

        return array_map(fn(array $row) => $this->hydrate($row), $request->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return TeachingSession[]
     */
    public function findAll(): array
    {
        $request = $this->pdo->prepare('SELECT * FROM `teaching_sessions` ORDER BY `title`');
        $request->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $request->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findById(int $id): ?TeachingSession
    {
        $request = $this->pdo->prepare('SELECT * FROM `teaching_sessions` WHERE `id` = :id LIMIT 1');
        $request->execute(['id' => $id]);
        $row = $request->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function delete(int $id): bool
    {
        $request = $this->pdo->prepare('DELETE FROM `teaching_sessions` WHERE `id` = :id');
        $request->execute(['id' => $id]);

        return $request->rowCount() > 0;
    }

    /**
     * @return int[]
     */
    public function findAssignedGroupIds(int $sessionId): array
    {
        $request = $this->pdo->prepare(
            'SELECT `group_id` FROM `session_groups` WHERE `session_id` = :session_id'
        );
        $request->execute(['session_id' => $sessionId]);

        return array_map('intval', $request->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Renvoie les IDs distincts des groupes assignés aux séances d'un professeur.
     *
     * @return int[]
     */
    public function findGroupIdsForProfessor(int $professorId): array
    {
        $request = $this->pdo->prepare(
            'SELECT DISTINCT sg.`group_id`
             FROM `session_groups` sg
             INNER JOIN `teaching_sessions` ts ON ts.`id` = sg.`session_id`
             WHERE ts.`professor_id` = :professor_id'
        );
        $request->execute(['professor_id' => $professorId]);

        return array_map('intval', $request->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param int[] $groupIds
     */
    public function setGroups(int $sessionId, array $groupIds): bool
    {
        try {
            $this->pdo->beginTransaction();

            $delete = $this->pdo->prepare('DELETE FROM `session_groups` WHERE `session_id` = :session_id');
            $delete->execute(['session_id' => $sessionId]);

            $insert = $this->pdo->prepare(
                'INSERT INTO `session_groups` (`session_id`, `group_id`) VALUES (:session_id, :group_id)'
            );
            foreach (array_unique($groupIds) as $groupId) {
                $insert->execute([
                    'session_id' => $sessionId,
                    'group_id'   => $groupId,
                ]);
            }

            $this->pdo->commit();
            return true;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): TeachingSession
    {
        return new TeachingSession(
            (int) $row['id'],
            (string) $row['title'],
            (string) $row['type'],
            (int) $row['professor_id'],
            $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }
}