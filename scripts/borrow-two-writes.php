<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;

// scripts/borrow-two-writes.php (v1) : emprunt en deux ecritures SEPAREES.
// Usage : php scripts/borrow-two-writes.php <userId> <itemId> [--panne]
// --panne : option de laboratoire qui simule une panne entre les deux ecritures.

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
    fwrite(STDERR, 'Usage : php scripts/borrow-two-writes.php <userId> <itemId> [--panne]' . PHP_EOL);
    exit(2);
}

$userId = (int) $arguments[0];
$itemId = (int) $arguments[1];

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$items = new ItemDao($pdo);
$loans = new LoanDao($pdo);

$item = $items->findById($itemId);
if ($item === null) {
    echo 'Materiel inconnu.', PHP_EOL;
    exit(1);
}
if ($item['available_quantity'] < 1) {
    echo 'Aucune unite disponible.', PHP_EOL;
    exit(1);
}

try {
    // Ecriture 1 : diminuer le stock
    $items->updateAvailableQuantity($itemId, $item['available_quantity'] - 1);

    if ($simulateFailure) {
        throw new RuntimeException('Panne simulee entre les deux ecritures.');
    }

    // Ecriture 2 : creer l'emprunt
    $loanId = $loans->create($userId, $itemId);
    echo "Emprunt {$loanId} enregistre.", PHP_EOL;
} catch (Throwable $error) {
    echo 'Echec : ', $error->getMessage(), PHP_EOL;
    exit(1);
}
