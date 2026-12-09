<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;

// scripts/race-borrow.php : reproduit la logique de la v2 (lire le stock, puis
// ecrire la valeur calculee) avec une pause entre la lecture et l'ecriture,
// pour rendre une course reproductible a la main avec deux terminaux.
// Usage : php scripts/race-borrow.php <userId> <itemId> <pauseSecondes> [--sans-protection]
// --sans-protection : desactive, pour CETTE connexion seulement, la detection de
//                     conflit d'ecriture du serveur (innodb_snapshot_isolation).

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_values(array_filter(
    array_slice($argv, 1),
    static fn (string $argument): bool => !str_starts_with($argument, '--')
));
$withoutProtection = in_array('--sans-protection', $argv, true);

if (count($arguments) !== 3 || array_filter($arguments, static fn (string $a): bool => !ctype_digit($a)) !== []) {
    fwrite(STDERR, 'Usage : php scripts/race-borrow.php <userId> <itemId> <pauseSecondes> [--sans-protection]' . PHP_EOL);
    exit(2);
}

[$userId, $itemId, $pause] = array_map('intval', $arguments);

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
if ($withoutProtection) {
    $pdo->exec('SET SESSION innodb_snapshot_isolation = OFF');
    echo 'Protection du serveur desactivee pour cette connexion.', PHP_EOL;
}

$items = new ItemDao($pdo);
$loans = new LoanDao($pdo);
$runner = new TransactionRunner($pdo);

try {
    $loanId = $runner->run(function () use ($items, $loans, $userId, $itemId, $pause): int {
        $item = $items->findById($itemId);
        if ($item === null) {
            throw new RuntimeException('Materiel inconnu.');
        }

        $available = (int) $item['available_quantity'];
        if ($available < 1) {
            throw new RuntimeException('Aucune unite disponible.');
        }

        echo "Lu : {$available} unite(s) disponible(s). Pause de {$pause} s...", PHP_EOL;
        sleep($pause);

        $items->updateAvailableQuantity($itemId, $available - 1);

        return $loans->create($userId, $itemId);
    });
    echo "Emprunt {$loanId} enregistre.", PHP_EOL;
} catch (Throwable $error) {
    echo 'Echec : ', $error->getMessage(), PHP_EOL;
    exit(1);
}
