<?php

declare(strict_types=1);

namespace PretMateriel\Service;

use InvalidArgumentException;
use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;

/**
 * Operations de pret. Chaque operation ecrit dans plusieurs tables et
 * s'execute donc dans une seule transaction.
 *
 * Attention (etape 3) : le stock est lu puis ecrit avec une valeur calculee.
 * Cette version protege contre une panne, pas contre deux emprunteurs simultanes.
 */
final class LoanService
{
    public function __construct(
        private ItemDao $items,
        private LoanDao $loans,
        private TransactionRunner $transactions,
    ) {
    }

    /** Retourne l'identifiant de l'emprunt cree. */
    public function borrow(int $userId, int $itemId): int
    {
        if ($userId < 1 || $itemId < 1) {
            throw new InvalidArgumentException('Identifiant invalide.');
        }

        return $this->transactions->run(function () use ($userId, $itemId): int {
            $item = $this->items->findById($itemId);
            if ($item === null) {
                throw new BusinessRuleViolation('Materiel inconnu.');
            }

            $available = (int) $item['available_quantity'];
            if ($available < 1) {
                throw new BusinessRuleViolation('Aucune unite disponible.');
            }

            $this->items->updateAvailableQuantity($itemId, $available - 1);

            return $this->loans->create($userId, $itemId);
        });
    }

    public function giveBack(int $userId, int $loanId): void
    {
        if ($userId < 1 || $loanId < 1) {
            throw new InvalidArgumentException('Identifiant invalide.');
        }

        $this->transactions->run(function () use ($userId, $loanId): void {
            $loan = $this->loans->findByIdForUser($loanId, $userId);
            if ($loan === null) {
                throw new BusinessRuleViolation('Emprunt introuvable.');
            }
            if ($loan['returned_at'] !== null) {
                throw new BusinessRuleViolation('Emprunt deja rendu.');
            }

            if ($this->loans->markReturnedForUser($loanId, $userId) !== 1) {
                throw new BusinessRuleViolation('Emprunt deja rendu ou introuvable.');
            }

            $itemId = (int) $loan['item_id'];
            $item = $this->items->findById($itemId);
            if ($item === null) {
                throw new BusinessRuleViolation('Materiel inconnu.');
            }

            $this->items->updateAvailableQuantity($itemId, (int) $item['available_quantity'] + 1);
        });
    }
}
