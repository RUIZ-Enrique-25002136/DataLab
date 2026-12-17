<?php

namespace App\Models;

/**
 * Groupe enregistré dans la table `student_groups`.
 */
final class StudentGroup
{
    public const TRACK_CRYPTO = 'A';
    public const TRACK_DEV    = 'B';

    /** @var array<string, string> */
    public const TRACKS = [
        self::TRACK_CRYPTO => 'Groupe A (Crypto)',
        self::TRACK_DEV    => 'Groupe B (Dev)',
    ];

    /**
     * @param int         $id          Identifiant en base
     * @param int         $promotionId Identifiant de la promotion (1ère, 2ème ou 3ème année)
     * @param string      $name        Nom du groupe (ex. TD1, GA1, GA1-TP1)
     * @param string      $type        Type de groupe ('TD' ou 'TP')
     * @param string|null $track       Option ('A' = Crypto, 'B' = Dev, ou null en 1ère année)
     * @param int|null    $parent_id   ID du TD parent pour un TP (null pour un TD)
     * @param string      $status      Statut ('provisional' ou 'final')
     */
    public function __construct(
        public readonly int $id,
        public readonly int $promotionId,
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $track,
        public readonly ?int $parent_id,
        public readonly string $status,
    ) {}

    /**
     * Renvoie le libellé de l'option (Groupe A (Crypto), Groupe B (Dev), ou Tronc commun).
     */
    public function trackLabel(): string
    {
        if ($this->track === null) {
            return 'Tronc commun';
        }

        return self::TRACKS[$this->track] ?? $this->track;
    }
}
