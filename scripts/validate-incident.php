<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Service\LoanService;

// scripts/validate-incident.php : tests de non-regression des incidents de l'etape 6.
// INC-2 : la liste des emprunts d'un utilisateur ne contient que SES emprunts (regle R4).
// Travaille UNIQUEMENT sur la base pret_test.
// Usage : php scripts/validate-incident.php

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$host = getenv('DB_HOST');
$user = getenv('DB_USER');
$password = getenv('DB_PASSWORD');
if ($host === false || $user === false || $password === false) {
    fwrite(STDERR, 'Configuration de base de donnees absente.' . PHP_EOL);
    exit(2);
}

$pdo = new PDO(
    "mysql:host={$host};dbname=pret_test;charset=utf8mb4",
    $user,
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'pret_test') {
    fwrite(STDERR, 'Base inattendue : arret avant toute ecriture.' . PHP_EOL);
    exit(2);
}

$items = new ItemDao($pdo);
$loans = new LoanDao($pdo);
$runner = new TransactionRunner($pdo);
$service = new LoanService($items, $loans, $runner);

$failures = 0;
$total = 0;

$check = static function (string $label, bool $condition) use (&$failures, &$total): void {
    $total++;
    if (!$condition) {
        $failures++;
    }
    echo ($condition ? 'PASS  ' : 'FAIL  '), $label, PHP_EOL;
};

$reset = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM loans');
    $pdo->exec('DELETE FROM items');
    $pdo->exec('DELETE FROM users');
    $pdo->exec("INSERT INTO users (id, name) VALUES (1, 'Alice Test'), (2, 'Bob Test'), (3, 'Camille Test')");
    $pdo->exec(
        "INSERT INTO items (id, label, category, total_quantity, available_quantity, version) VALUES
         (1, 'Portable de test', 'Informatique', 5, 4, 1),
         (2, 'Videoprojecteur de test', 'Projection', 1, 1, 1),
         (3, 'Webcam de test', 'Visio', 1, 1, 1),
         (4, 'Casque de test', 'Visio', 2, 2, 1)"
    );
    $pdo->exec(
        "INSERT INTO loans (id, user_id, item_id, borrowed_at) VALUES (1, 1, 1, '2026-12-01 09:00:00')"
    );
};

// --- INC-2 : confidentialite de la liste des emprunts -------------------------
$reset();
$aliceLoans = $loans->findAllForUser(1);
$check('T40 Alice : sa liste contient son emprunt initial', count($aliceLoans) === 1 && $aliceLoans[0]['user_id'] === 1);
$check('T41 Bob n\'a aucun emprunt : sa liste est vide', $loans->findAllForUser(2) === []);

$service->borrow(2, 3);
$bobLoans = $loans->findAllForUser(2);
$check('T42 Bob : sa liste contient uniquement son emprunt', count($bobLoans) === 1 && $bobLoans[0]['user_id'] === 2 && $bobLoans[0]['item_id'] === 3);
$check('T42 Alice : sa liste ne contient rien de Bob', count($loans->findAllForUser(1)) === 1);

$service->borrow(1, 4);
$aliceLoans = $loans->findAllForUser(1);
$aliceIds = array_map(static fn (array $loan): int => $loan['id'], $aliceLoans);
$sortedIds = $aliceIds;
sort($sortedIds);
$check('T43 Alice : deux emprunts, tous a elle, tries par identifiant', count($aliceLoans) === 2 && $aliceIds === $sortedIds
    && array_filter($aliceLoans, static fn (array $loan): bool => $loan['user_id'] !== 1) === []);
$check('T44 utilisateur inconnu : liste vide', $loans->findAllForUser(999) === []);

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
