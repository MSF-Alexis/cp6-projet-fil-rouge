<?php

declare(strict_types=1);

// scripts/check-env.php : releve des versions et controle du laboratoire (v0).
// Usage : docker compose exec apache-php-dev php scripts/check-env.php
// Autre base : docker compose exec -e DB_NAME=pret_test apache-php-dev php scripts/check-env.php

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

echo 'PHP              : ', PHP_VERSION, PHP_EOL;
echo 'pdo_mysql        : ', extension_loaded('pdo_mysql') ? 'present' : 'ABSENT', PHP_EOL;

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';

$info = $pdo->query(
    'SELECT VERSION() AS version, DATABASE() AS db, @@transaction_isolation AS isolation, '
    . '@@innodb_snapshot_isolation AS snapshot, @@autocommit AS autocommit'
)->fetch();

echo 'Serveur SQL      : ', $info['version'], PHP_EOL;
echo 'Base courante    : ', $info['db'], PHP_EOL;
echo 'Isolation        : ', $info['isolation'], PHP_EOL;
echo 'Snapshot isol.   : ', $info['snapshot'], PHP_EOL;
echo 'Autocommit       : ', $info['autocommit'], PHP_EOL;

foreach (['users', 'items', 'loans'] as $table) {
    $count = $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    echo str_pad("Lignes {$table}", 17), ': ', $count, PHP_EOL;
}

$broken = $pdo->query(
    'SELECT i.id FROM items i '
    . 'LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL '
    . 'GROUP BY i.id, i.total_quantity, i.available_quantity '
    . 'HAVING i.available_quantity <> i.total_quantity - COUNT(l.id)'
)->fetchAll();

echo 'Invariant stock  : ', $broken === [] ? 'OK' : 'INCOHERENT', PHP_EOL;
exit($broken === [] ? 0 : 1);
