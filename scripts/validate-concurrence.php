<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;

// scripts/validate-concurrence.php : scenarios de concurrence DETERMINISTES.
// Un seul processus, deux connexions (A et B) dont on controle l'ordre des etapes.
// Aucune pause, aucun chronometre : on verifie des codes d'erreur et des etats.
// Travaille UNIQUEMENT sur la base pret_test.
// Usage : php scripts/validate-concurrence.php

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

$connect = static function () use ($host, $user, $password): PDO {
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

    return $pdo;
};

$pdoA = $connect();
$pdoB = $connect();

if ($pdoA->query('SELECT CONNECTION_ID()')->fetchColumn() === $pdoB->query('SELECT CONNECTION_ID()')->fetchColumn()) {
    fwrite(STDERR, 'Les deux connexions doivent etre distinctes.' . PHP_EOL);
    exit(2);
}

$itemsA = new ItemDao($pdoA);
$itemsB = new ItemDao($pdoB);
$loansA = new LoanDao($pdoA);

$failures = 0;
$total = 0;

$check = static function (string $label, bool $condition) use (&$failures, &$total): void {
    $total++;
    if (!$condition) {
        $failures++;
    }
    echo ($condition ? 'PASS  ' : 'FAIL  '), $label, PHP_EOL;
};

$throws = static function (callable $operation): ?Throwable {
    try {
        $operation();
    } catch (Throwable $error) {
        return $error;
    }

    return null;
};

$driverCode = static fn (?Throwable $error): ?int => $error instanceof PDOException
    ? (isset($error->errorInfo[1]) ? (int) $error->errorInfo[1] : null)
    : null;

$reset = static function () use ($pdoA): void {
    $pdoA->exec('DELETE FROM loans');
    $pdoA->exec('DELETE FROM items');
    $pdoA->exec('DELETE FROM users');
    $pdoA->exec("INSERT INTO users (id, name) VALUES (1, 'Alice Test'), (2, 'Bob Test'), (3, 'Camille Test')");
    $pdoA->exec(
        "INSERT INTO items (id, label, category, total_quantity, available_quantity, version) VALUES
         (1, 'Portable de test', 'Informatique', 5, 4, 1),
         (2, 'Videoprojecteur de test', 'Projection', 1, 1, 1),
         (3, 'Adaptateur de test', 'Informatique', 3, 3, 1)"
    );
    $pdoA->exec(
        "INSERT INTO loans (id, user_id, item_id, borrowed_at) VALUES (1, 1, 1, '2026-12-01 09:00:00')"
    );
};

$stock = static fn (int $itemId): int => (int) $pdoA
    ->query("SELECT available_quantity FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$loanCountForItem = static fn (int $itemId): int => (int) $pdoA
    ->query("SELECT COUNT(*) FROM loans WHERE item_id = {$itemId}")
    ->fetchColumn();

$invariantOk = static fn (): bool => $pdoA->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING i.available_quantity <> i.total_quantity - COUNT(l.id)'
)->fetchAll() === [];

// --- C3 : instruction conditionnelle de la v3 sous concurrence -----------------
// A retire la derniere unite sans valider. B tente la meme operation : il doit
// etre bloque (erreur 1205 grace a un delai de verrou reduit a 1 s pour B seul),
// puis, une fois A valide, B doit recevoir un refus metier (0 ligne modifiee).
$reset();
$pdoB->exec('SET SESSION innodb_lock_wait_timeout = 1');

$pdoA->beginTransaction();
$check('C3 A retire la derniere unite (1 ligne modifiee)', $itemsA->decrementAvailableIfPositive(2) === 1);

$pdoB->beginTransaction();
$error = $throws(fn () => $itemsB->decrementAvailableIfPositive(2));
$check('C3 B est bloque par le verrou de A (erreur 1205)', $driverCode($error) === 1205);
if ($pdoB->inTransaction()) {
    $pdoB->rollBack();
}

$loansA->create(1, 2);
$pdoA->commit();
$check('C3 apres validation de A : stock a 0', $stock(2) === 0);

$pdoB->beginTransaction();
$check('C3 B retente : aucune unite (0 ligne modifiee)', $itemsB->decrementAvailableIfPositive(2) === 0);
$pdoB->rollBack();

$check('C3 un seul emprunt pour le materiel 2', $loanCountForItem(2) === 1);
$check('C3 invariant de stock OK', $invariantOk());

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
