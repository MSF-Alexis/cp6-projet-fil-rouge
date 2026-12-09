<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\LoanDao;

// scripts/list-loans.php : liste les emprunts d'un utilisateur.
// Usage : php scripts/list-loans.php <userId>

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$arguments = array_slice($argv, 1);
if (count($arguments) !== 1 || !ctype_digit($arguments[0]) || (int) $arguments[0] < 1) {
    fwrite(STDERR, 'Usage : php scripts/list-loans.php <userId>' . PHP_EOL);
    exit(2);
}

$userId = (int) $arguments[0];

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$loans = new LoanDao($pdo);

$rows = $loans->findAllForUser($userId);

echo 'Emprunts de l\'utilisateur ', $userId, PHP_EOL;
if ($rows === []) {
    echo '(aucun)', PHP_EOL;
    exit(0);
}

echo str_pad('id', 4), str_pad('user', 6), str_pad('materiel', 24), str_pad('emprunte_le', 22), 'rendu_le', PHP_EOL;
foreach ($rows as $row) {
    echo str_pad((string) $row['id'], 4), str_pad((string) $row['user_id'], 6),
        str_pad((string) $row['item_label'], 24), str_pad((string) $row['borrowed_at'], 22),
        $row['returned_at'] ?? '-', PHP_EOL;
}
