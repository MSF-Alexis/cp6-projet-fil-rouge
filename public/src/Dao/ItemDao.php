<?php

declare(strict_types=1);

namespace PretMateriel\Dao;

use PDO;

/**
 * Acces aux donnees de la table items.
 *
 * Contrat des retours :
 * - findById : tableau associatif, ou null si le materiel n'existe pas.
 * - findAll : liste de tableaux associatifs, vide si aucun materiel.
 * - updateAvailableQuantity : 1 si la valeur a change, 0 si le materiel est
 *   absent ou si la valeur etait deja identique.
 * Toute erreur technique (connexion, SQL) reste une exception PDO.
 */
final class ItemDao
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<int, array<string, int|string>> */
    public function findAll(): array
    {
        $statement = $this->pdo->query(
            'SELECT id, label, category, total_quantity, available_quantity, version
             FROM items
             ORDER BY id'
        );

        return array_map($this->normalize(...), $statement->fetchAll());
    }

    /** @return array<string, int|string>|null */
    public function findById(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, label, category, total_quantity, available_quantity, version
             FROM items
             WHERE id = :id'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->normalize($row);
    }

    public function updateAvailableQuantity(int $id, int $newQuantity): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE items SET available_quantity = :quantity WHERE id = :id'
        );
        $statement->execute(['quantity' => $newQuantity, 'id' => $id]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int|string>
     */
    private function normalize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'category' => (string) $row['category'],
            'total_quantity' => (int) $row['total_quantity'],
            'available_quantity' => (int) $row['available_quantity'],
            'version' => (int) $row['version'],
        ];
    }
}
