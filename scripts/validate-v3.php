<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\ItemService;
use PretMateriel\Service\LoanService;

// scripts/validate-v3.php : verification automatique des ajouts de l'etape 3.
// Travaille UNIQUEMENT sur la base pret_test. A lancer APRES validate-v2.php,
// qui doit continuer a passer avec le code v3 (non-regression).
// Les cas de concurrence reelle (deux terminaux) se verifient a la main : voir le guide.
// Usage : php scripts/validate-v3.php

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
$itemService = new ItemService($items);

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

$field = static fn (int $itemId, string $column): mixed => $pdo
    ->query("SELECT {$column} FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$loanCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM loans')->fetchColumn();

$invariantOk = static fn (): bool => $pdo->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING i.available_quantity <> i.total_quantity - COUNT(l.id)'
)->fetchAll() === [];

// --- Mise a jour conditionnelle du stock ------------------------------------
$reset();
$check('T14 decrementation : premiere unite retiree', $items->decrementAvailableIfPositive(2) === 1);
$check('T14 decrementation : stock a 0', $stock(2) === 0);
$check('T14 decrementation : refus a 0 (retour 0)', $items->decrementAvailableIfPositive(2) === 0);
$check('T14 decrementation : le stock ne devient pas negatif', $stock(2) === 0);
$check('T14 decrementation : materiel inconnu (retour 0)', $items->decrementAvailableIfPositive(999) === 0);

$reset();
$check('T15 incrementation : une unite remise', $items->incrementAvailableIfBelowTotal(1) === 1);
$check('T15 incrementation : stock a 5', $stock(1) === 5);
$check('T15 incrementation : refus au maximum (retour 0)', $items->incrementAvailableIfBelowTotal(1) === 0);
$check('T15 incrementation : le stock ne depasse pas le total', $stock(1) === 5);

// --- Service d'emprunt v3 ----------------------------------------------------
$reset();
$service->borrow(1, 2);
$error = $throws(fn () => $service->borrow(2, 2));
$check('T16 derniere unite : deuxieme emprunt refuse (refus metier)', $error instanceof BusinessRuleViolation);
$check('T16 derniere unite : un seul emprunt cree pour le materiel 2', (int) $pdo->query('SELECT COUNT(*) FROM loans WHERE item_id = 2')->fetchColumn() === 1);
$check('T16 derniere unite : invariant OK', $invariantOk());

$reset();
$calls = 0;
$counting = new LoanService($items, $loans, $runner, static function () use (&$calls): void {
    $calls++;
});
$counting->borrow(1, 2);
$check('T17 point d\'observation : appele une fois apres une ecriture reussie', $calls === 1);
$throws(fn () => $counting->borrow(2, 2));
$check('T17 point d\'observation : non appele en cas de refus', $calls === 1);

// --- Controle de version sur la fiche ----------------------------------------
$reset();
$check('T18 version : modification avec la bonne version (retour 1)', $items->updateDetailsIfVersion(3, 'Adaptateur v2', 'Informatique', 1) === 1);
$check('T18 version : la version augmente', (int) $field(3, 'version') === 2);
$check('T18 version : ancienne version refusee (retour 0)', $items->updateDetailsIfVersion(3, 'Ecrase', 'Informatique', 1) === 0);
$check('T18 version : la fiche n\'a pas ete ecrasee', $field(3, 'label') === 'Adaptateur v2');

$error = $throws(fn () => $itemService->correctDetails(3, 'Ecrase', 'Informatique', 1));
$check('T19 service : formulaire perime refuse (refus metier)', $error instanceof BusinessRuleViolation && str_contains($error->getMessage(), 'modifiee'));
$itemService->correctDetails(3, 'Adaptateur v3', 'Visio', 2);
$check('T19 service : bonne version acceptee', $field(3, 'label') === 'Adaptateur v3' && (int) $field(3, 'version') === 3);
$error = $throws(fn () => $itemService->correctDetails(3, '   ', 'Visio', 3));
$check('T19 service : libelle vide refuse', $error instanceof BusinessRuleViolation);
$error = $throws(fn () => $itemService->correctDetails(999, 'Inconnu', 'Visio', 1));
$check('T19 service : materiel inconnu refuse', $error instanceof BusinessRuleViolation && $error->getMessage() === 'Materiel inconnu.');

// --- Demonstration : l'ecriture sans version ecrase silencieusement ------------
$reset();
$first = $items->updateDetails(3, 'Libelle de A', 'Informatique');
$second = $items->updateDetails(3, 'Adaptateur de test', 'Visio');
$check('T20 sans version : les deux ecritures reussissent sans alerte', $first === 1 && $second === 1);
$check('T20 sans version : la correction de A est perdue', $field(3, 'label') === 'Adaptateur de test');

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
