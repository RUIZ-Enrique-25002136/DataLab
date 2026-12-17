<?php

namespace App\Models;

/**
 * Groupe enregistré dans la table `student_groups`.
 */
final class StudentGroup
{
    /**
     * @param int      $id        Identifiant en base
     * @param string   $name      Nom du groupe (ex. TD1, TP1A)
     * @param string   $type      Type de groupe ('TD' ou 'TP')
     * @param int      $capacity  Capacité maximale (30 pour TD, 15 pour TP)
     * @param int|null $parent_id ID du TD parent pour un TP (null pour un TD)
     * @param string   $status    Statut ('provisional' ou 'final')
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $type,
        public readonly int $capacity,
        public readonly ?int $parent_id,
        public readonly string $status,
    ) {}
}