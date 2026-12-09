<?php

declare(strict_types=1);

namespace PretMateriel\Service;

use Closure;
use InvalidArgumentException;
use LogicException;
use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;

/**
 * Operations de pret. Chaque operation ecrit dans plusieurs tables et
 * s'execute dans une seule transaction.
 *
 * v3 : le stock n'est plus lu puis reecrit. Il est modifie par une instruction
 * unique et conditionnelle, qui calcule la nouvelle valeur dans la base.
 *
 * $labPause : point d'observation de LABORATOIRE, appele entre l'ecriture du
 * stock et la creation de l'emprunt pour rendre une attente reproductible.
 * Ne jamais l'utiliser dans une application reelle.
 */
final class LoanService
{
    public function __construct(
        private ItemDao $items,
        private LoanDao $loans,
        private TransactionRunner $transactions,
        private ?Closure $labPause = null,
    ) {
    }

    /** Retourne l'identifiant de l'emprunt cree. */
    public function borrow(int $userId, int $itemId): int
    {
        if ($userId < 1 || $itemId < 1) {
            throw new InvalidArgumentException('Identifiant invalide.');
        }

        return $this->transactions->run(function () use ($userId, $itemId): int {
            if ($this->items->decrementAvailableIfPositive($itemId) !== 1) {
                $item = $this->items->findById($itemId);
                throw new BusinessRuleViolation(
                    $item === null ? 'Materiel inconnu.' : 'Aucune unite disponible.'
                );
            }

            if ($this->labPause !== null) {
                ($this->labPause)();
            }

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

            if ($this->items->incrementAvailableIfBelowTotal((int) $loan['item_id']) !== 1) {
                // Le stock est deja au maximum alors qu'un emprunt etait en cours :
                // donnees incoherentes, ce n'est pas une erreur de l'utilisateur.
                throw new LogicException('Incoherence : impossible de remettre une unite en stock.');
            }
        });
    }
}
