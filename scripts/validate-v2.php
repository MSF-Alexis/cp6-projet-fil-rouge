<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';


use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/validate-v2.php : verification automatique du code de l'etape 2.
// Travaille UNIQUEMENT sur la base pret_test (donnees de test recreees a chaque cas).
// Usage : php scripts/validate-v2.php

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

$stock = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT available_quantity FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$loanCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM loans')->fetchColumn();

$returnedAt = static fn (int $loanId): mixed => $pdo
    ->query("SELECT returned_at FROM loans WHERE id = {$loanId}")
    ->fetchColumn();

$invariantOk = static fn (): bool => $pdo->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING i.available_quantity <> i.total_quantity - COUNT(l.id)'
)->fetchAll() === [];

// --- Emprunt ---------------------------------------------------------------
$reset();
$loanId = $service->borrow(1, 2);
$check('T1  emprunt reussi : identifiant retourne', $loanId > 0);
$check('T1  emprunt reussi : stock du videoprojecteur a 0', $stock(2) === 0);
$check('T1  emprunt reussi : un emprunt de plus', $loanCount() === 2);
$check('T1  emprunt reussi : invariant OK', $invariantOk());

$error = $throws(fn () => $service->borrow(2, 2));
$check('T2  plus d\'unite : refus metier', $error instanceof BusinessRuleViolation);
$check('T2  plus d\'unite : stock et emprunts inchanges', $stock(2) === 0 && $loanCount() === 2);

$error = $throws(fn () => $service->borrow(1, 42));
$check('T3  materiel inconnu : refus metier', $error instanceof BusinessRuleViolation);

$reset();
$error = $throws(fn () => $service->borrow(99, 3));
$check('T4  utilisateur inconnu : panne technique (pas un refus metier)', $error !== null && !$error instanceof BusinessRuleViolation);
$check('T4  utilisateur inconnu : stock restaure par le rollback', $stock(3) === 3);
$check('T4  utilisateur inconnu : aucun emprunt cree', $loanCount() === 1);
$check('T4  utilisateur inconnu : invariant OK', $invariantOk());
$check('T4  utilisateur inconnu : aucune transaction restee ouverte', !$pdo->inTransaction());

$error = $throws(fn () => $service->borrow(0, 1));
$check('T5  identifiant invalide : InvalidArgumentException', $error instanceof InvalidArgumentException);

// --- Retour ----------------------------------------------------------------
$reset();
$service->giveBack(1, 1);
$check('T6  retour reussi : stock du portable a 5', $stock(1) === 5);
$check('T6  retour reussi : emprunt cloture', $returnedAt(1) !== null);
$check('T6  retour reussi : invariant OK', $invariantOk());

$error = $throws(fn () => $service->giveBack(1, 1));
$check('T7  retour deja fait : refus metier', $error instanceof BusinessRuleViolation);
$check('T7  retour deja fait : stock inchange', $stock(1) === 5);

$reset();
$error = $throws(fn () => $service->giveBack(2, 1));
$check('T8  retour par un autre utilisateur : refus metier', $error instanceof BusinessRuleViolation);
$check('T8  retour par un autre utilisateur : emprunt toujours en cours', $returnedAt(1) === null && $stock(1) === 4);

$reset();
$pdo->exec('UPDATE items SET available_quantity = total_quantity WHERE id = 1');
$error = $throws(fn () => $service->giveBack(1, 1));
$check('T9  retour impossible (stock deja maximal) : panne technique', $error !== null && !$error instanceof BusinessRuleViolation);
$check('T9  retour annule : emprunt non cloture', $returnedAt(1) === null);
$check('T9  retour annule : stock inchange', $stock(1) === 5);
$check('T9  retour annule : aucune transaction restee ouverte', !$pdo->inTransaction());

// --- Frontiere transactionnelle --------------------------------------------
$reset();
$result = $runner->run(fn () => $items->updateAvailableQuantity(3, 2));
$check('T10 commit : resultat de l\'operation retourne', $result === 1);
$check('T10 commit : modification conservee', $stock(3) === 2);

$reset();
$error = $throws(fn () => $runner->run(function () use ($items): void {
    $items->updateAvailableQuantity(3, 2);
    throw new RuntimeException('test');
}));
$check('T11 rollback : exception d\'origine relancee', $error instanceof RuntimeException && $error->getMessage() === 'test');
$check('T11 rollback : modification annulee', $stock(3) === 3);
$check('T11 rollback : aucune transaction restee ouverte', !$pdo->inTransaction());

$reset();
$pdo->beginTransaction();
$error = $throws(fn () => $runner->run(static fn () => null));
$pdo->rollBack();
$check('T12 imbrication refusee : LogicException', $error instanceof LogicException);

// --- Contrat des DAO -------------------------------------------------------
$reset();
$check('T13 ItemDao::findById inconnu : null', $items->findById(999) === null);
$check('T13 ItemDao::updateAvailableQuantity inconnu : 0', $items->updateAvailableQuantity(999, 1) === 0);
$check('T13 LoanDao::findByIdForUser autre utilisateur : null', $loans->findByIdForUser(1, 2) === null);
$check('T13 LoanDao::markReturnedForUser autre utilisateur : 0', $loans->markReturnedForUser(1, 2) === 0);
$check('T13 LoanDao::markReturnedForUser proprietaire : 1', $loans->markReturnedForUser(1, 1) === 1);
$check('T13 LoanDao::markReturnedForUser deja rendu : 0', $loans->markReturnedForUser(1, 1) === 0);

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
