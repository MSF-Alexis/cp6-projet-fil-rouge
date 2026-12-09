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
 * - findByIdForUpdate : comme findById, mais la ligne est verrouillee jusqu'a la
 *   fin de la transaction (lecture verrouillante, derniere version validee).
 *   A appeler dans une transaction : en autocommit, le verrou est relache
 *   aussitot et ne protege rien.
 * - updateAvailableQuantity : 1 si la valeur a change, 0 si le materiel est
 *   absent ou si la valeur etait deja identique. (Ecriture d'une valeur
 *   calculee par l'appelant : exposee a la perte de mise a jour.)
 * - decrementAvailableIfPositive : 1 si une unite a ete retiree, 0 si le
 *   materiel est absent ou si le stock est deja a 0.
 * - incrementAvailableIfBelowTotal : 1 si une unite a ete remise, 0 si le
 *   materiel est absent ou si le stock est deja egal au total.
 * - updateDetails : nombre de lignes modifiees, SANS controle de version.
 * - updateDetailsIfVersion : 1 si la fiche a ete modifiee (la version
 *   augmente), 0 si le materiel est absent ou si la version attendue n'est
 *   plus la version courante.
 * Toute erreur technique (connexion, SQL, contrainte) reste une exception PDO.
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

    /**
     * Lecture verrouillante : lit la derniere version validee de la ligne et la
     * verrouille jusqu'a la fin de la transaction.
     *
     * @return array<string, int|string>|null
     */
    public function findByIdForUpdate(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, label, category, total_quantity, available_quantity, version
             FROM items
             WHERE id = :id
             FOR UPDATE'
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

    public function decrementAvailableIfPositive(int $id): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE items
             SET available_quantity = available_quantity - 1
             WHERE id = :id AND available_quantity > 0'
        );
        $statement->execute(['id' => $id]);

        return $statement->rowCount();
    }

    public function incrementAvailableIfBelowTotal(int $id): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE items
             SET available_quantity = available_quantity + 1
             WHERE id = :id AND available_quantity < total_quantity'
        );
        $statement->execute(['id' => $id]);

        return $statement->rowCount();
    }

    public function updateDetails(int $id, string $label, string $category): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE items SET label = :label, category = :category WHERE id = :id'
        );
        $statement->execute(['label' => $label, 'category' => $category, 'id' => $id]);

        return $statement->rowCount();
    }

    public function updateDetailsIfVersion(int $id, string $label, string $category, int $expectedVersion): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE items
             SET label = :label, category = :category, version = version + 1
             WHERE id = :id AND version = :expected_version'
        );
        $statement->execute([
            'label' => $label,
            'category' => $category,
            'id' => $id,
            'expected_version' => $expectedVersion,
        ]);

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
