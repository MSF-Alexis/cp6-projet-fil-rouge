<?php

declare(strict_types=1);

// scripts/show-state.php : etat du catalogue, des emprunts et controle du stock.
// N'utilise volontairement aucun DAO : on ne controle pas un composant avec lui-meme.
// Usage : php scripts/show-state.php

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';

$items = $pdo->query(
    'SELECT i.id, i.label, i.available_quantity, i.total_quantity, i.version,
            COUNT(l.id) AS active_loans
     FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.label, i.available_quantity, i.total_quantity, i.version
     ORDER BY i.id'
)->fetchAll();

echo 'MATERIEL', PHP_EOL;
echo str_pad('id', 4), str_pad('libelle', 24), str_pad('dispo/total', 13),
    str_pad('version', 9), 'en_cours', PHP_EOL;

$anomalies = [];
foreach ($items as $item) {
    $available = (int) $item['available_quantity'];
    $total = (int) $item['total_quantity'];
    $active = (int) $item['active_loans'];

    echo str_pad((string) $item['id'], 4), str_pad((string) $item['label'], 24),
        str_pad($available . '/' . $total, 13), str_pad((string) $item['version'], 9),
        $active, PHP_EOL;

    if ($available !== $total - $active) {
        $anomalies[] = sprintf(
            'materiel %d : attendu %d, constate %d',
            $item['id'],
            $total - $active,
            $available
        );
    }
}

$loans = $pdo->query(
    'SELECT id, user_id, item_id, borrowed_at, returned_at FROM loans ORDER BY id'
)->fetchAll();

echo PHP_EOL, 'EMPRUNTS', PHP_EOL;
echo str_pad('id', 4), str_pad('user', 6), str_pad('materiel', 10),
    str_pad('emprunte_le', 22), 'rendu_le', PHP_EOL;
foreach ($loans as $loan) {
    echo str_pad((string) $loan['id'], 4), str_pad((string) $loan['user_id'], 6),
        str_pad((string) $loan['item_id'], 10), str_pad((string) $loan['borrowed_at'], 22),
        $loan['returned_at'] ?? '-', PHP_EOL;
}

echo PHP_EOL;
if ($anomalies === []) {
    echo 'Invariant stock : OK', PHP_EOL;
    exit(0);
}

echo 'Invariant stock : INCOHERENT', PHP_EOL;
foreach ($anomalies as $anomaly) {
    echo '  - ', $anomaly, PHP_EOL;
}
exit(1);
