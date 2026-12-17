<?php

namespace App\Models;

use PDO;

/**
 * Accès à la table `promotions`.
 */
final class PromotionRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Renvoie toutes les promotions, triées par année croissante.
     *
     * @return Promotion[]
     */
    public function findAll(): array
    {
        $request = $this->pdo->prepare('SELECT * FROM `promotions` ORDER BY `year` ASC');
        $request->execute();

        return array_map(fn(array $row) => $this->hydrate($row), $request->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Cherche une promotion par son identifiant.
     */
    public function findById(int $id): ?Promotion
    {
        $request = $this->pdo->prepare('SELECT * FROM `promotions` WHERE `id` = :id LIMIT 1');
        $request->execute(['id' => $id]);
        $row = $request->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Promotion
    {
        return new Promotion(
            (int) $row['id'],
            (string) $row['name'],
            (int) $row['year'],
        );
    }
}
