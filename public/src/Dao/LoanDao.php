<?php

declare(strict_types=1);

namespace PretMateriel\Dao;

use PDO;

/**
 * Acces aux donnees de la table loans.
 *
 * Regle R4 : toute lecture ou cloture d'emprunt est filtree par utilisateur.
 * Le DAO applique le critere recu ; il n'authentifie personne.
 *
 * Contrat des retours :
 * - create : identifiant du nouvel emprunt. Une cle etrangere invalide
 *   (utilisateur ou materiel inexistant) leve une exception PDO.
 * - findByIdForUser : tableau associatif, ou null si l'emprunt n'existe pas
 *   ou n'appartient pas a cet utilisateur.
 * - findAllForUser : liste de tableaux associatifs, vide si aucun emprunt.
 * - markReturnedForUser : 1 si l'emprunt de cet utilisateur vient d'etre
 *   cloture ; 0 s'il n'existe pas, appartient a un autre utilisateur ou est
 *   deja rendu.
 */
final class LoanDao
{
    public function __construct(private PDO $pdo)
    {
    }

    public function create(int $userId, int $itemId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO loans (user_id, item_id) VALUES (:user_id, :item_id)'
        );
        $statement->execute(['user_id' => $userId, 'item_id' => $itemId]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, int|string|null>|null */
    public function findByIdForUser(int $loanId, int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT l.id, l.user_id, l.item_id, i.label AS item_label,
                    l.borrowed_at, l.returned_at
             FROM loans l
             JOIN items i ON i.id = l.item_id
             WHERE l.id = :loan_id AND l.user_id = :user_id'
        );
        $statement->execute(['loan_id' => $loanId, 'user_id' => $userId]);
        $row = $statement->fetch();

        return $row === false ? null : $this->normalize($row);
    }

    /** @return array<int, array<string, int|string|null>> */
    public function findAllForUser(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT l.id, l.user_id, l.item_id, i.label AS item_label,
                    l.borrowed_at, l.returned_at
             FROM loans l
             JOIN items i ON i.id = l.item_id
             WHERE l.user_id = :user_id
             ORDER BY l.id'
        );
        $statement->execute(['user_id' => $userId]);

        return array_map($this->normalize(...), $statement->fetchAll());
    }

    public function markReturnedForUser(int $loanId, int $userId): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE loans
             SET returned_at = CURRENT_TIMESTAMP
             WHERE id = :loan_id AND user_id = :user_id AND returned_at IS NULL'
        );
        $statement->execute(['loan_id' => $loanId, 'user_id' => $userId]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int|string|null>
     */
    private function normalize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'item_id' => (int) $row['item_id'],
            'item_label' => (string) $row['item_label'],
            'borrowed_at' => (string) $row['borrowed_at'],
            'returned_at' => $row['returned_at'] === null ? null : (string) $row['returned_at'],
        ];
    }
}
