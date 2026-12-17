<?php

namespace App\Models;

/**
 * Groupe enregistré dans la table `student_groups`.
 */
final class TeachingSession
{
    /**
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly string $type,
        public readonly int $professorId,
        public readonly ?string $createdAt,
    ) {}
}