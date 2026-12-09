<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/borrow.php (v2) : emprunt via le service transactionnel.
// Usage : php scripts/borrow.php <userId> <itemId>

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_slice($argv, 1);
if (count($arguments) !== 2 || !ctype_digit($arguments[0]) || !ctype_digit($arguments[1])) {
    fwrite(STDERR, 'Usage : php scripts/borrow.php <userId> <itemId>' . PHP_EOL);
    exit(2);
}

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$service = new LoanService(new ItemDao($pdo), new LoanDao($pdo), new TransactionRunner($pdo));

try {
    $loanId = $service->borrow((int) $arguments[0], (int) $arguments[1]);
    echo "Emprunt {$loanId} enregistre.", PHP_EOL;
} catch (BusinessRuleViolation | InvalidArgumentException $error) {
    echo 'Refuse : ', $error->getMessage(), PHP_EOL;
    exit(1);
} catch (Throwable $error) {
    $incident = bin2hex(random_bytes(4));
    // Detail technique reserve au journal (visible ici car le laboratoire affiche le journal).
    error_log(sprintf('incident %s : %s : %s', $incident, $error::class, $error->getMessage()));
    echo "Erreur technique. Reference : {$incident}", PHP_EOL;
    exit(1);
}
