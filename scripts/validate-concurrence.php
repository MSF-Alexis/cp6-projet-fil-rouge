<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;

// scripts/validate-concurrence.php : scenarios de concurrence DETERMINISTES.
// Un seul processus, plusieurs connexions dont on controle l'ordre des etapes.
// Aucune pause, aucun chronometre : on verifie des codes d'erreur et des etats.
// Travaille UNIQUEMENT sur la base pret_test.
// C1 a C3 : etape 3. C4 : etape 4 (necessite ItemDao::findByIdForUpdate).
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

// Les colonnes de quantite sont UNSIGNED : sans CAST, une soustraction negative
// (total 1 - 2 emprunts) leve l'erreur 1690 au lieu de signaler l'incoherence.
$invariantOk = static fn (): bool => $pdoA->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING CAST(i.available_quantity AS SIGNED) <> CAST(i.total_quantity AS SIGNED) - COUNT(l.id)'
)->fetchAll() === [];

// --- C1 : perte de mise a jour SANS protection ---------------------------------
$reset();
$c1a = $connect();
$c1b = $connect();
$c1a->exec('SET SESSION innodb_snapshot_isolation = OFF');
$c1b->exec('SET SESSION innodb_snapshot_isolation = OFF');
$c1ItemsA = new ItemDao($c1a);
$c1ItemsB = new ItemDao($c1b);
$c1LoansA = new LoanDao($c1a);
$c1LoansB = new LoanDao($c1b);

$c1a->beginTransaction();
$c1b->beginTransaction();
$seenByA = (int) $c1ItemsA->findById(2)['available_quantity'];
$seenByB = (int) $c1ItemsB->findById(2)['available_quantity'];
$check('C1 A et B lisent la meme valeur de stock (1)', $seenByA === 1 && $seenByB === 1);

$c1ItemsA->updateAvailableQuantity(2, $seenByA - 1);
$c1LoansA->create(1, 2);
$c1a->commit();

$error = $throws(function () use ($c1ItemsB, $c1LoansB, $c1b, $seenByB): void {
    $c1ItemsB->updateAvailableQuantity(2, $seenByB - 1);
    $c1LoansB->create(2, 2);
    $c1b->commit();
});
$check('C1 sans protection : l\'ecriture de B n\'est pas refusee', $error === null);
$check('C1 sans protection : deux emprunts pour une seule unite', $loanCountForItem(2) === 2);
$check('C1 sans protection : l\'invariant de stock est rompu', !$invariantOk());
unset($c1a, $c1b, $c1ItemsA, $c1ItemsB, $c1LoansA, $c1LoansB);

// --- C2 : meme scenario AVEC la protection par defaut ---------------------------
$reset();
$c2a = $connect();
$c2b = $connect();
$c2a->exec('SET SESSION innodb_snapshot_isolation = ON');
$c2b->exec('SET SESSION innodb_snapshot_isolation = ON');
$c2ItemsA = new ItemDao($c2a);
$c2ItemsB = new ItemDao($c2b);
$c2LoansA = new LoanDao($c2a);

$c2a->beginTransaction();
$c2b->beginTransaction();
$seenByA = (int) $c2ItemsA->findById(2)['available_quantity'];
$seenByB = (int) $c2ItemsB->findById(2)['available_quantity'];

$c2ItemsA->updateAvailableQuantity(2, $seenByA - 1);
$c2LoansA->create(1, 2);
$c2a->commit();

$error = $throws(function () use ($c2ItemsB, $seenByB): void {
    $c2ItemsB->updateAvailableQuantity(2, $seenByB - 1);
});
$check('C2 avec protection : l\'ecriture de B est refusee (erreur 1020)', $driverCode($error) === 1020);
if ($c2b->inTransaction()) {
    $c2b->rollBack();
}
$check('C2 avec protection : un seul emprunt pour le materiel 2', $loanCountForItem(2) === 1);
$check('C2 avec protection : invariant de stock OK', $invariantOk());
unset($c2a, $c2b, $c2ItemsA, $c2ItemsB, $c2LoansA);

// --- C3 : instruction conditionnelle de la v3 sous concurrence -----------------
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

// --- C4 : ce que voient les connexions (etape 4) -------------------------------
// A ouvre une transaction et lit le stock du materiel 3 (3 unites). B retire une
// unite en autocommit : sa modification est validee immediatement. A relit, puis
// fait une lecture verrouillante. Resultats selon le niveau d'isolation.
$runC4 = static function (string $level, string $snapshot) use ($connect, $reset, $throws, $driverCode): array {
    $reset();
    $a = $connect();
    $a->exec("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
    $a->exec("SET SESSION innodb_snapshot_isolation = {$snapshot}");
    $b = $connect();
    $itemsOfA = new ItemDao($a);
    $itemsOfB = new ItemDao($b);

    $a->beginTransaction();
    $before = (int) $itemsOfA->findById(3)['available_quantity'];
    $itemsOfB->decrementAvailableIfPositive(3);
    $afterPlain = (int) $itemsOfA->findById(3)['available_quantity'];

    $locked = null;
    $error = $throws(function () use ($itemsOfA, &$locked): void {
        $locked = (int) $itemsOfA->findByIdForUpdate(3)['available_quantity'];
    });
    if ($a->inTransaction()) {
        $a->rollBack();
    }

    return ['before' => $before, 'afterPlain' => $afterPlain, 'locked' => $locked, 'code' => $driverCode($error)];
};

$repeatableOn = $runC4('REPEATABLE READ', 'ON');
$check('C4 RR, snapshot ON : la lecture ordinaire ne voit pas le commit de B (3 puis 3)', $repeatableOn['before'] === 3 && $repeatableOn['afterPlain'] === 3);
$check('C4 RR, snapshot ON : la lecture verrouillante est refusee (erreur 1020)', $repeatableOn['code'] === 1020);

$repeatableOff = $runC4('REPEATABLE READ', 'OFF');
$check('C4 RR, snapshot OFF : la lecture ordinaire reste a 3', $repeatableOff['afterPlain'] === 3);
$check('C4 RR, snapshot OFF : la lecture verrouillante voit la valeur validee (2)', $repeatableOff['locked'] === 2 && $repeatableOff['code'] === null);

$committed = $runC4('READ COMMITTED', 'ON');
$check('C4 RC : la lecture ordinaire voit le commit de B (2)', $committed['afterPlain'] === 2);
$check('C4 RC : la lecture verrouillante voit aussi 2', $committed['locked'] === 2 && $committed['code'] === null);

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
