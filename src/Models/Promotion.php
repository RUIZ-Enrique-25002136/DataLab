<?php

namespace App\Models;

/**
 * Promotion (année de formation) enregistrée dans la table `promotions`.
 */
final class Promotion
{
    /**
     * @param int    $id   Identifiant en base
     * @param string $name Libellé (ex. "1ère année", "2ème année", "3ème année")
     * @param int    $year Numéro d'année (1, 2 ou 3)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $year,
    ) {}
}
