<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;

// scripts/borrow-transaction.php (v2, premiere version) : l'emprunt dans UNE transaction,
// ecrite "a la main" dans le script.
// Usage : php scripts/borrow-transaction.php <userId> <itemId> [--panne]
// --panne : option de laboratoire, panne simulee entre les deux ecritures.

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_values(array_filter(
    array_slice($argv, 1),
    static fn (string $argument): bool => !str_starts_with($argument, '--')
));
$simulateFailure = in_array('--panne', $argv, true);

if (count($arguments) !== 2 || !ctype_digit($arguments[0]) || !ctype_digit($arguments[1])) {
    fwrite(STDERR, 'Usage : php scripts/borrow-transaction.php <userId> <itemId> [--panne]' . PHP_EOL);
    exit(2);
}

$userId = (int) $arguments[0];
$itemId = (int) $arguments[1];

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$items = new ItemDao($pdo);
$loans = new LoanDao($pdo);

$pdo->beginTransaction();

try {
    $item = $items->findById($itemId);
    if ($item === null) {
        throw new RuntimeException('Materiel inconnu.');
    }
    if ($item['available_quantity'] < 1) {
        throw new RuntimeException('Aucune unite disponible.');
    }

    // Ecriture 1 : diminuer le stock
    $items->updateAvailableQuantity($itemId, $item['available_quantity'] - 1);

    if ($simulateFailure) {
        throw new RuntimeException('Panne simulee entre les deux ecritures.');
    }

    // Ecriture 2 : creer l'emprunt
    $loanId = $loans->create($userId, $itemId);

    $pdo->commit();
    echo "Emprunt {$loanId} enregistre.", PHP_EOL;
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo 'Echec (operation annulee) : ', $error->getMessage(), PHP_EOL;
    exit(1);
}
