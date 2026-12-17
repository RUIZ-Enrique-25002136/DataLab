<?php

namespace App\Models;

use PDO;
use PDOException;

/**
 * Accès aux tables `student_groups` et `group_members`.
 */
final class GroupRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Renvoie tous les groupes, triés par année, option, type (TD puis TP) et nom.
     *
     * @return StudentGroup[]
     */
    public function findAll(): array
    {
        $request = $this->pdo->prepare(
            'SELECT g.*
             FROM `student_groups` g
             INNER JOIN `promotions` p ON p.`id` = g.`promotion_id`
             ORDER BY p.`year` ASC, g.`track` ASC, g.`type` ASC, g.`name` ASC'
        );
        $request->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $request->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Renvoie tous les groupes d'un type donné ('TD' ou 'TP'), triés par année, option et nom.
     *
     * @return StudentGroup[]
     */
    public function findByType(string $type): array
    {
        $request = $this->pdo->prepare(
            'SELECT g.*
             FROM `student_groups` g
             INNER JOIN `promotions` p ON p.`id` = g.`promotion_id`
             WHERE g.`type` = :type
             ORDER BY p.`year` ASC, g.`track` ASC, g.`name` ASC'
        );
        $request->execute(['type' => $type]);

        return array_map(fn(array $row) => $this->hydrate($row), $request->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cherche un groupe par son identifiant.
     */
    public function findById(int $id): ?StudentGroup
    {
        $request = $this->pdo->prepare('SELECT * FROM `student_groups` WHERE `id` = :id LIMIT 1');
        $request->execute(['id' => $id]);
        $row = $request->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Crée un nouveau groupe (en statut 'provisional' par défaut) et renvoie son ID,
     * ou null si un groupe du même nom existe déjà dans cette promotion.
     *
     * @throws PDOException En cas d'erreur SQL autre qu'une violation de contrainte d'unicité
     */
    public function create(int $promotionId, string $name, string $type, ?string $track = null, ?int $parentId = null): ?int
    {
        $request = $this->pdo->prepare(
            'INSERT INTO `student_groups` (`promotion_id`, `name`, `type`, `track`, `parent_id`)
             VALUES (:promotion_id, :name, :type, :track, :parent_id)'
        );
        try {
            $request->execute([
                'promotion_id' => $promotionId,
                'name'         => $name,
                'type'         => $type,
                'track'        => $track,
                'parent_id'    => $parentId,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return null;
            }
            error_log('GroupRepository::create() failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Supprime un groupe (les TP enfants et affectations suivent grâce à ON DELETE CASCADE).
     */
    public function delete(int $id): bool
    {
        $request = $this->pdo->prepare('DELETE FROM `student_groups` WHERE `id` = :id');
        $request->execute(['id' => $id]);

        return $request->rowCount() > 0;
    }

    /**
     * Change le statut d'un groupe ('provisional' ou 'final').
     */
    public function updateStatus(int $groupId, string $status): bool
    {
        $request = $this->pdo->prepare('UPDATE `student_groups` SET `status` = :status WHERE `id` = :id');
        try {
            return $request->execute(['status' => $status, 'id' => $groupId]);
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Passe tous les groupes provisoires en statut définitif.
     */
    public function finalizeAll(): bool
    {
        $request = $this->pdo->prepare("UPDATE `student_groups` SET `status` = 'final' WHERE `status` = 'provisional'");
        try {
            return $request->execute();
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Compte le nombre d'élèves actuellement dans un groupe.
     */
    public function countMembers(int $groupId): int
    {
        $request = $this->pdo->prepare('SELECT COUNT(*) FROM `group_members` WHERE `group_id` = :group_id');
        $request->execute(['group_id' => $groupId]);

        return (int) $request->fetchColumn();
    }

    /**
     * Renvoie les élèves inscrits dans un groupe donné.
     *
     * @return User[]
     */
    public function findMembers(int $groupId): array
    {
        $request = $this->pdo->prepare(
            'SELECT u.*
             FROM `users` u
             INNER JOIN `group_members` gm ON gm.`user_id` = u.`id`
             WHERE gm.`group_id` = :group_id
             ORDER BY u.`login`, u.`email`'
        );
        $request->execute(['group_id' => $groupId]);

        return array_map(
            fn(array $row) => new User(
                (int) $row['id'],
                (string) $row['email'],
                isset($row['password']) ? (string) $row['password'] : null,
                (bool) $row['verified'],
                (int) ($row['role'] ?? 1),
                isset($row['login']) ? (string) $row['login'] : null,
                isset($row['created_at']) ? (string) $row['created_at'] : null,
                isset($row['activation_expires_at']) ? (string) $row['activation_expires_at'] : null,
            ),
            $request->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Renvoie un tableau associatif [user_id => group_id] pour pré-sélectionner
     * le groupe de chaque élève dans la vue admin (priorité au TP si l'élève est dans un TP + son TD parent).
     *
     * @return array<int, int>
     */
    public function findStudentGroupMap(): array
    {
        $request = $this->pdo->prepare(
            'SELECT gm.`user_id`, gm.`group_id`
             FROM `group_members` gm
             INNER JOIN `student_groups` g ON g.`id` = gm.`group_id`
             ORDER BY g.`type` ASC'
        );
        $request->execute();

        $map = [];
        foreach ($request->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['user_id']] = (int) $row['group_id'];
        }

        return $map;
    }

    /**
     * Assigne (ou déplace) un élève vers un groupe.
     * Si le groupe est un TP rattaché à un TD, inscrit aussi l'élève dans le TD parent.
     * Renvoie false si le groupe n'existe pas.
     */
    public function assignStudent(int $userId, int $groupId): bool
    {
        $group = $this->findById($groupId);
        if ($group === null) {
            return false;
        }

        try {
            $this->pdo->beginTransaction();

            $delete = $this->pdo->prepare('DELETE FROM `group_members` WHERE `user_id` = :user_id');
            $delete->execute(['user_id' => $userId]);

            $insert = $this->pdo->prepare(
                'INSERT INTO `group_members` (`group_id`, `user_id`) VALUES (:group_id, :user_id)'
            );
            $insert->execute(['group_id' => $groupId, 'user_id' => $userId]);

            if ($group->type === 'TP' && $group->parent_id !== null) {
                $insert->execute(['group_id' => $group->parent_id, 'user_id' => $userId]);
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
     * Retire un élève de son groupe actuel.
     *
     * @param int $userId Identifiant de l'élève
     * @return bool
     */
    public function removeStudent(int $userId): bool
    {
        $request = $this->pdo->prepare('DELETE FROM `group_members` WHERE `user_id` = :user_id');
        $request->execute(['user_id' => $userId]);

        return $request->rowCount() > 0;
    }

    /**
     * Retire un élève d'un groupe donné (et des TP enfants s'il s'agit d'un TD).
     */
    public function removeStudentFromGroup(int $userId, int $groupId): bool
    {
        $group = $this->findById($groupId);
        if ($group === null) {
            return false;
        }

        try {
            $this->pdo->beginTransaction();

            $delete = $this->pdo->prepare(
                'DELETE FROM `group_members` WHERE `group_id` = :group_id AND `user_id` = :user_id'
            );
            $delete->execute(['group_id' => $groupId, 'user_id' => $userId]);
            $removed = $delete->rowCount();

            if ($group->type === 'TD') {
                $deleteChildren = $this->pdo->prepare(
                    'DELETE gm
                     FROM `group_members` gm
                     INNER JOIN `student_groups` g ON g.`id` = gm.`group_id`
                     WHERE gm.`user_id` = :user_id AND g.`parent_id` = :td_id'
                );
                $deleteChildren->execute(['user_id' => $userId, 'td_id' => $groupId]);
                $removed += $deleteChildren->rowCount();
            }

            $this->pdo->commit();
            return $removed > 0;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return false;
        }
    }

    /**
     * Transforme une ligne SQL de `student_groups` en objet StudentGroup.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): StudentGroup
    {
        return new StudentGroup(
            (int) $row['id'],
            (int) $row['promotion_id'],
            (string) $row['name'],
            (string) $row['type'],
            $row['track'] !== null ? (string) $row['track'] : null,
            $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            (string) $row['status'],
        );
    }
}