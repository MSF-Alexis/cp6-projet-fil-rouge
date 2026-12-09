<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/borrow-kit.php : emprunt d'un kit de plusieurs materiels, en une transaction.
// Usage : php scripts/borrow-kit.php <userId> <itemId,itemId,...>
// Exemple : php scripts/borrow-kit.php 1 4,3   (casque puis webcam : l'ordre demande est libre)

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$arguments = array_slice($argv, 1);
if (count($arguments) !== 2 || !ctype_digit($arguments[0]) || preg_match('/^\d+(,\d+)*$/', $arguments[1]) !== 1) {
    fwrite(STDERR, 'Usage : php scripts/borrow-kit.php <userId> <itemId,itemId,...>' . PHP_EOL);
    exit(2);
}

$userId = (int) $arguments[0];
$itemIds = array_map('intval', explode(',', $arguments[1]));

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$service = new LoanService(new ItemDao($pdo), new LoanDao($pdo), new TransactionRunner($pdo));

try {
    $loanIds = $service->borrowKit($userId, $itemIds);
    echo 'Kit emprunte : emprunts ', implode(', ', $loanIds), '.', PHP_EOL;
} catch (BusinessRuleViolation | InvalidArgumentException $error) {
    echo 'Refuse : ', $error->getMessage(), PHP_EOL;
    exit(1);
} catch (Throwable $error) {
    $incident = bin2hex(random_bytes(4));
    error_log(sprintf('incident %s : %s : %s', $incident, $error::class, $error->getMessage()));
    echo "Erreur technique. Reference : {$incident}", PHP_EOL;
    exit(1);
}
