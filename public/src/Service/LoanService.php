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
 * v5 : borrowKit emprunte plusieurs materiels d'un coup, dans un ordre d'acces
 * fixe, avec reprise bornee en cas d'interblocage.
 *
 * $labPause : point d'observation de LABORATOIRE, appele entre l'ecriture du
 * stock et la creation de l'emprunt (borrow), ou apres le verrouillage du
 * premier materiel (borrowKit, swapItem), pour rendre une attente reproductible.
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

    /**
     * Emprunte plusieurs materiels d'un coup (un "kit") dans UNE transaction :
     * tout est emprunte, ou rien.
     *
     * Les lignes sont verrouillees dans l'ordre croissant des identifiants, quel que
     * soit l'ordre demande : deux kits qui partagent des materiels s'attendent alors
     * l'un l'autre au lieu de se bloquer mutuellement (interblocage). Tous les
     * materiels sont verrouilles et verifies AVANT la premiere ecriture. Une
     * transaction annulee par le moteur (interblocage, ligne modifiee depuis
     * l'instantane) est rejouee, au plus trois fois.
     *
     * @param list<int> $itemIds
     * @return list<int> identifiants des emprunts crees, dans l'ordre croissant des materiels
     */
    public function borrowKit(int $userId, array $itemIds): array
    {
        if ($userId < 1 || $itemIds === []) {
            throw new InvalidArgumentException('Identifiant invalide.');
        }
        foreach ($itemIds as $itemId) {
            if (!is_int($itemId) || $itemId < 1) {
                throw new InvalidArgumentException('Identifiant invalide.');
            }
        }
        if (count(array_unique($itemIds)) !== count($itemIds)) {
            throw new InvalidArgumentException('Un materiel ne peut apparaitre qu\'une fois dans un kit.');
        }

        $ordered = $itemIds;
        sort($ordered);

        return $this->transactions->runWithRetry(function () use ($userId, $ordered): array {
            foreach ($ordered as $position => $itemId) {
                $item = $this->items->findByIdForUpdate($itemId);
                if ($item === null) {
                    throw new BusinessRuleViolation('Materiel inconnu.');
                }
                if ((int) $item['available_quantity'] < 1) {
                    throw new BusinessRuleViolation(sprintf('Aucune unite disponible : %s.', $item['label']));
                }

                if ($position === 0 && $this->labPause !== null) {
                    ($this->labPause)();
                }
            }

            $loanIds = [];
            foreach ($ordered as $itemId) {
                if ($this->items->decrementAvailableIfPositive($itemId) !== 1) {
                    throw new LogicException('Incoherence : materiel verrouille mais stock non decrementable.');
                }
                $loanIds[] = $this->loans->create($userId, $itemId);
            }

            return $loanIds;
        });
    }

    /**
     * Echange un emprunt en cours contre un autre materiel, dans UNE transaction :
     * l'emprunt $loanId est rendu et un nouvel emprunt de $newItemId est cree.
     * Retourne l'identifiant du nouvel emprunt.
     *
     * Les deux lignes de materiel sont verrouillees dans l'ordre croissant des
     * identifiants, quel que soit le sens de l'echange, pour que deux echanges croises
     * ne s'interbloquent pas. Toute verification precede la premiere ecriture. Une
     * transaction annulee par le moteur est rejouee, au plus trois fois.
     */
    public function swapItem(int $userId, int $loanId, int $newItemId): int
    {
        if ($userId < 1 || $loanId < 1 || $newItemId < 1) {
            throw new InvalidArgumentException('Identifiant invalide.');
        }

        return $this->transactions->runWithRetry(function () use ($userId, $loanId, $newItemId): int {
            $loan = $this->loans->findByIdForUser($loanId, $userId);
            if ($loan === null) {
                throw new BusinessRuleViolation('Emprunt introuvable.');
            }
            if ($loan['returned_at'] !== null) {
                throw new BusinessRuleViolation('Emprunt deja rendu.');
            }

            $oldItemId = (int) $loan['item_id'];
            if ($oldItemId === $newItemId) {
                throw new BusinessRuleViolation('Le materiel demande est deja emprunte.');
            }

            $ordered = [$oldItemId, $newItemId];
            sort($ordered);

            foreach ($ordered as $position => $itemId) {
                $item = $this->items->findByIdForUpdate($itemId);
                if ($item === null) {
                    throw new BusinessRuleViolation('Materiel inconnu.');
                }
                if ($itemId === $newItemId && (int) $item['available_quantity'] < 1) {
                    throw new BusinessRuleViolation(sprintf('Aucune unite disponible : %s.', $item['label']));
                }

                if ($position === 0 && $this->labPause !== null) {
                    ($this->labPause)();
                }
            }

            if ($this->loans->markReturnedForUser($loanId, $userId) !== 1) {
                throw new BusinessRuleViolation('Emprunt deja rendu ou introuvable.');
            }
            if ($this->items->incrementAvailableIfBelowTotal($oldItemId) !== 1) {
                throw new LogicException('Incoherence : impossible de remettre une unite en stock.');
            }
            if ($this->items->decrementAvailableIfPositive($newItemId) !== 1) {
                throw new LogicException('Incoherence : materiel verrouille mais stock non decrementable.');
            }

            return $this->loans->create($userId, $newItemId);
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
