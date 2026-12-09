<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/borrow-slow.php : emprunt via le service v3, avec une pause de LABORATOIRE
// entre l'ecriture du stock et la creation de l'emprunt.
// Usage : php scripts/borrow-slow.php <userId> <itemId> <pauseSecondes>

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_slice($argv, 1);
if (count($arguments) !== 3 || array_filter($arguments, static fn (string $a): bool => !ctype_digit($a)) !== []) {
    fwrite(STDERR, 'Usage : php scripts/borrow-slow.php <userId> <itemId> <pauseSecondes>' . PHP_EOL);
    exit(2);
}

[$userId, $itemId, $pause] = array_map('intval', $arguments);

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';

$labPause = static function () use ($pause): void {
    echo "Stock decremente, emprunt pas encore cree. Pause de {$pause} s...", PHP_EOL;
    sleep($pause);
};

$service = new LoanService(new ItemDao($pdo), new LoanDao($pdo), new TransactionRunner($pdo), $labPause);

try {
    $loanId = $service->borrow($userId, $itemId);
    echo "Emprunt {$loanId} enregistre.", PHP_EOL;
} catch (BusinessRuleViolation | InvalidArgumentException $error) {
    echo 'Refuse : ', $error->getMessage(), PHP_EOL;
    exit(1);
} catch (Throwable $error) {
    $incident = bin2hex(random_bytes(4));
    error_log(sprintf('incident %s : %s : %s', $incident, $error::class, $error->getMessage()));
    echo "Erreur technique. Reference : {$incident}", PHP_EOL;
    exit(1);
}
