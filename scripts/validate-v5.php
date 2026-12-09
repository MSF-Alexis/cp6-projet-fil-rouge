<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/validate-v5.php : verification automatique des ajouts de l'etape 5
// (emprunt de kit, reprise bornee). Un seul processus, aucune attente.
// Travaille UNIQUEMENT sur la base pret_test. A lancer APRES validate-v2, v3,
// validate-concurrence et validate-v4 (non-regression).
// Usage : php scripts/validate-v5.php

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

$throws = static function (callable $operation): ?Throwable {
    try {
        $operation();
    } catch (Throwable $error) {
        return $error;
    }

    return null;
};

// Jeu de donnees du kit de visioconference : materiel 3 (webcam, 1 unite) et
// materiel 4 (casque, 2 unites).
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

$stock = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT available_quantity FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$loanCountForItem = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT COUNT(*) FROM loans WHERE item_id = {$itemId}")
    ->fetchColumn();

$loanIdForItem = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT MIN(id) FROM loans WHERE item_id = {$itemId}")
    ->fetchColumn();

$invariantOk = static fn (): bool => $pdo->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING CAST(i.available_quantity AS SIGNED) <> CAST(i.total_quantity AS SIGNED) - COUNT(l.id)'
)->fetchAll() === [];

$driverError = static function (int $code): PDOException {
    $error = new PDOException('simulation');
    $error->errorInfo = ['HY000', $code, 'simulation'];

    return $error;
};

// --- Emprunt d'un kit --------------------------------------------------------
$reset();
$ids = $service->borrowKit(1, [3, 4]);
$check('T25 kit : deux emprunts crees', count($ids) === 2);
$check('T25 kit : stock de la webcam a 0 et du casque a 1', $stock(3) === 0 && $stock(4) === 1);
$check('T25 kit : un emprunt par materiel', $loanCountForItem(3) === 1 && $loanCountForItem(4) === 1);
$check('T25 kit : invariant de stock OK', $invariantOk());

$reset();
$service->borrowKit(1, [4, 3]);
$check('T26 kit : emprunts crees dans l\'ordre croissant des materiels, quel que soit l\'ordre demande', $loanIdForItem(3) < $loanIdForItem(4));

// Le casque devient indisponible (2 unites empruntees) : le kit doit etre refuse
// en entier, y compris pour la webcam, verrouillee et verifiee avant lui.
$reset();
$service->borrow(1, 4);
$service->borrow(2, 4);
$error = $throws(fn () => $service->borrowKit(3, [3, 4]));
$check('T27 kit partiel : refus metier', $error instanceof BusinessRuleViolation);
$check('T27 kit partiel : la webcam n\'est pas empruntee', $stock(3) === 1 && $loanCountForItem(3) === 0);
$check('T27 kit partiel : invariant de stock OK', $invariantOk());
$check('T27 kit partiel : aucune transaction restee ouverte', !$pdo->inTransaction());

$reset();
$error = $throws(fn () => $service->borrowKit(1, [3, 999]));
$check('T28 materiel inconnu : refus metier', $error instanceof BusinessRuleViolation && $error->getMessage() === 'Materiel inconnu.');
$check('T28 materiel inconnu : la webcam n\'est pas empruntee', $stock(3) === 1);

$check('T29 kit vide : InvalidArgumentException', $throws(fn () => $service->borrowKit(1, [])) instanceof InvalidArgumentException);
$check('T29 doublon : InvalidArgumentException', $throws(fn () => $service->borrowKit(1, [3, 3])) instanceof InvalidArgumentException);
$check('T29 identifiant nul : InvalidArgumentException', $throws(fn () => $service->borrowKit(1, [0, 3])) instanceof InvalidArgumentException);
$check('T29 utilisateur invalide : InvalidArgumentException', $throws(fn () => $service->borrowKit(0, [3, 4])) instanceof InvalidArgumentException);

$reset();
$calls = 0;
$observed = new LoanService($items, $loans, $runner, static function () use (&$calls): void {
    $calls++;
});
$observed->borrowKit(1, [3, 4]);
$check('T30 point d\'observation : appele une fois apres le verrouillage du premier materiel', $calls === 1);

// --- Reprise bornee ----------------------------------------------------------
// Attention : une fonction fleche (fn) copie les variables de l'exterieur ; pour compter
// les essais depuis l'exterieur, on utilise des fonctions classiques avec use (&$variable).
$attempts = 0;
$result = $runner->runWithRetry(function () use (&$attempts, $driverError): string {
    $attempts++;
    if ($attempts === 1) {
        throw $driverError(1213);
    }

    return 'ok';
});
$check('T31 reprise : un interblocage (1213) est rejoue puis reussit', $result === 'ok' && $attempts === 2);

$attempts = 0;
$runner->runWithRetry(function () use (&$attempts, $driverError): void {
    $attempts++;
    if ($attempts === 1) {
        throw $driverError(1020);
    }
});
$check('T32 reprise : un conflit d\'instantane (1020) est rejoue', $attempts === 2);

$attempts = 0;
$error = $throws(function () use ($runner, &$attempts, $driverError): void {
    $runner->runWithRetry(function () use (&$attempts, $driverError): void {
        $attempts++;
        throw $driverError(1205);
    });
});
$check('T33 reprise : une attente trop longue (1205) n\'est pas rejouee', $attempts === 1 && $error instanceof PDOException);

$attempts = 0;
$error = $throws(function () use ($runner, &$attempts): void {
    $runner->runWithRetry(function () use (&$attempts): void {
        $attempts++;
        throw new BusinessRuleViolation('Refus.');
    });
});
$check('T34 reprise : un refus metier n\'est pas rejoue', $attempts === 1 && $error instanceof BusinessRuleViolation);

$attempts = 0;
$error = $throws(function () use ($runner, &$attempts, $driverError): void {
    $runner->runWithRetry(function () use (&$attempts, $driverError): void {
        $attempts++;
        throw $driverError(1213);
    });
});
$check('T35 reprise : abandon apres 3 essais, erreur propagee', $attempts === 3 && $error instanceof PDOException && (int) $error->errorInfo[1] === 1213);

$check('T36 reprise : au moins un essai exige', $throws(fn () => $runner->runWithRetry(static fn () => null, 0)) instanceof InvalidArgumentException);
$check('T36 reprise : aucune transaction restee ouverte', !$pdo->inTransaction());

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
