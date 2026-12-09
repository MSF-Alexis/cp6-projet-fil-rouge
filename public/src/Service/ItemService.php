<?php

declare(strict_types=1);

namespace PretMateriel\Service;

use InvalidArgumentException;
use PretMateriel\Dao\ItemDao;
use PretMateriel\Exception\BusinessRuleViolation;

/**
 * Correction de la fiche d'un materiel (libelle, categorie) avec controle de version.
 *
 * Une seule instruction d'ecriture : elle est atomique par elle-meme, aucune
 * transaction n'est necessaire. Le controle de version protege contre un
 * formulaire devenu perime, pas contre une panne.
 */
final class ItemService
{
    public function __construct(private ItemDao $items)
    {
    }

    public function correctDetails(int $itemId, string $label, string $category, int $expectedVersion): void
    {
        if ($itemId < 1 || $expectedVersion < 1) {
            throw new InvalidArgumentException('Identifiant ou version invalide.');
        }

        $label = trim($label);
        $category = trim($category);
        if ($label === '' || mb_strlen($label) > 100) {
            throw new BusinessRuleViolation('Libelle invalide.');
        }
        if ($category === '' || mb_strlen($category) > 50) {
            throw new BusinessRuleViolation('Categorie invalide.');
        }

        if ($this->items->updateDetailsIfVersion($itemId, $label, $category, $expectedVersion) === 1) {
            return;
        }

        $item = $this->items->findById($itemId);
        throw new BusinessRuleViolation(
            $item === null
                ? 'Materiel inconnu.'
                : 'Fiche modifiee entre-temps : rechargez avant de corriger.'
        );
    }
}
