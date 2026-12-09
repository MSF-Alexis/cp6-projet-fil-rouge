<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;

// scripts/validate-v4.php : verification automatique des ajouts de l'etape 4.
// Travaille UNIQUEMENT sur la base pret_test. A lancer APRES validate-v2.php,
// validate-v3.php et validate-concurrence.php (non-regression).
// Tant que ItemDao::findByIdForUpdate n'est pas ecrite, ce script echoue : c'est voulu.
// Usage : php scripts/validate-v4.php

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

$pdo = $connect();
$items = new ItemDao($pdo);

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

$reset = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM loans');
    $pdo->exec('DELETE FROM items');
    $pdo->exec('DELETE FROM users');
    $pdo->exec("INSERT INTO users (id, name) VALUES (1, 'Alice Test'), (2, 'Bob Test'), (3, 'Camille Test')");
    $pdo->exec(
        "INSERT INTO items (id, label, category, total_quantity, available_quantity, version) VALUES
         (1, 'Portable de test', 'Informatique', 5, 4, 1),
         (2, 'Videoprojecteur de test', 'Projection', 1, 1, 1),
         (3, 'Adaptateur de test', 'Informatique', 3, 3, 1)"
    );
    $pdo->exec(
        "INSERT INTO loans (id, user_id, item_id, borrowed_at) VALUES (1, 1, 1, '2026-12-01 09:00:00')"
    );
};

// --- Lecture verrouillante ----------------------------------------------------
$reset();
$pdo->beginTransaction();
$item = $items->findByIdForUpdate(2);
$check('T21 lecture verrouillante : la fiche est retournee', $item !== null && $item['id'] === 2 && $item['available_quantity'] === 1);
$pdo->rollBack();

$pdo->beginTransaction();
$check('T22 lecture verrouillante : materiel inconnu (null)', $items->findByIdForUpdate(999) === null);
$pdo->rollBack();

$other = $connect();
$other->exec('SET SESSION innodb_lock_wait_timeout = 1');
$otherItems = new ItemDao($other);

$pdo->beginTransaction();
$items->findByIdForUpdate(2);
$error = $throws(fn () => $otherItems->decrementAvailableIfPositive(2));
$code = $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? 0) : 0;
$check('T23 lecture verrouillante : une autre ecriture est bloquee (erreur 1205)', $code === 1205);
$pdo->rollBack();

$check('T24 apres la fin de la transaction : l\'ecriture est possible', $otherItems->decrementAvailableIfPositive(2) === 1);

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
