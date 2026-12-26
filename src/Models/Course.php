<?php

namespace App\Models;

final class Course
{
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?string $description,
        public readonly ?string $content,
        public readonly int $professorId,
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
    ) {}
}