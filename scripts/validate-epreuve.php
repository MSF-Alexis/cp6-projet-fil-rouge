<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/validate-epreuve.php : controle de l'epreuve pratique de l'etape 7.
// Fonction attendue : LoanService::swapItem(int $userId, int $loanId, int $newItemId): int
// Travaille UNIQUEMENT sur la base pret_test.
//   E1 a E9  : un seul processus (comportement, refus, aucune transaction ouverte, point d'observation).
//   E10      : deux processus, deux echanges CROISES (webcam vers casque et casque vers webcam),
//              synchronises par fichiers-signaux : aucun interblocage ne doit etre compte.
// Un 1205 isole du serveur de laboratoire fait rejouer E10 (3 essais au plus).
// Usage : php scripts/validate-epreuve.php
// Mode interne : php scripts/validate-epreuve.php worker <A|B> <dossier>

const SYNC_WAIT = 5.0;
const HOLD_WAIT = 1.5;
const GLOBAL_LIMIT = 30.0;
const MAX_RUNS = 3;

function connectTest(): PDO
{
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

    return $pdo;
}

function resetKitData(PDO $pdo): void
{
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
}

function signal(string $dir, string $name): void
{
    touch($dir . '/' . $name);
}

function waitFor(string $dir, string $name, float $seconds): bool
{
    $deadline = hrtime(true) + (int) round($seconds * 1_000_000_000);
    while (hrtime(true) < $deadline) {
        if (is_file($dir . '/' . $name)) {
            return true;
        }
        usleep(10000);
    }

    return is_file($dir . '/' . $name);
}

function deadlockCount(PDO $pdo): ?int
{
    $row = $pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetch(PDO::FETCH_NUM);

    return $row === false ? null : (int) $row[1];
}

/**
 * Bruit d'environnement connu : le serveur de laboratoire renvoie parfois l'erreur 1205
 * (delai d'attente depasse) bien avant le delai configure. Aucun scenario de ce script
 * n'attend un 1205 : si un processus en recoit un, le scenario est rejoue.
 *
 * @param array<string, array<string, mixed>> $results
 */
function hasSpuriousTimeout(array $results): bool
{
    foreach ($results as $result) {
        if (($result['outcome'] ?? '') === 'error' && ($result['code'] ?? null) === 1205) {
            return true;
        }
    }

    return false;
}

function runWorker(string $name, string $dir): int
{
    $other = $name === 'A' ? 'B' : 'A';
    $setup = json_decode((string) file_get_contents("{$dir}/setup.json"), true);
    $userId = $name === 'A' ? 1 : 2;
    $loanId = (int) ($setup['loan' . $name] ?? 0);
    // Alice echange la webcam (3) contre le casque (4) ; Bob echange le casque (4) contre la webcam (3).
    $newItemId = $name === 'A' ? 4 : 3;

    $result = ['outcome' => 'error', 'code' => null, 'detail' => ''];
    $pdo = null;

    try {
        $pdo = connectTest();
        $hook = static function () use ($dir, $name, $other): void {
            signal($dir, "holds_{$name}");
            waitFor($dir, "holds_{$other}", HOLD_WAIT);
        };
        $service = new LoanService(new ItemDao($pdo), new LoanDao($pdo), new TransactionRunner($pdo), $hook);

        signal($dir, "start_{$name}");
        if (!waitFor($dir, "start_{$other}", SYNC_WAIT)) {
            throw new RuntimeException('synchronisation impossible');
        }
        $service->swapItem($userId, $loanId, $newItemId);
        $result['outcome'] = 'committed';
    } catch (BusinessRuleViolation $error) {
        $result['outcome'] = 'refused';
        $result['detail'] = $error->getMessage();
    } catch (PDOException $error) {
        $code = (int) ($error->errorInfo[1] ?? 0);
        $result['outcome'] = $code === 1213 ? 'deadlock' : 'error';
        $result['code'] = $code;
        $result['detail'] = $error->getMessage();
    } catch (Throwable $error) {
        $result['detail'] = $error::class . ' : ' . $error->getMessage();
    }

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    file_put_contents("{$dir}/result_{$name}.json", json_encode($result));

    return 0;
}

if (($argv[1] ?? '') === 'worker') {
    exit(runWorker((string) $argv[2], (string) $argv[3]));
}

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$pdo = connectTest();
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

$stock = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT available_quantity FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$returnedAt = static fn (int $loanId): mixed => $pdo
    ->query("SELECT returned_at FROM loans WHERE id = {$loanId}")
    ->fetchColumn();

$loanCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM loans')->fetchColumn();

$invariantOk = static fn (): bool => $pdo->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING CAST(i.available_quantity AS SIGNED) <> CAST(i.total_quantity AS SIGNED) - COUNT(l.id)'
)->fetchAll() === [];

// --- E1 : echange reussi ---------------------------------------------------------
resetKitData($pdo);
$newLoanId = $service->swapItem(1, 1, 2);
$check('E1 echange reussi : l\'identifiant du nouvel emprunt est retourne', $newLoanId > 1);
$check('E1 echange reussi : l\'ancien emprunt est cloture', $returnedAt(1) !== null);
$check('E1 echange reussi : portable rendu (5) et videoprojecteur emprunte (0)', $stock(1) === 5 && $stock(2) === 0);
$newLoan = $loans->findByIdForUser($newLoanId, 1);
$check('E1 echange reussi : le nouvel emprunt appartient a Alice et porte sur le videoprojecteur', $newLoan !== null && $newLoan['item_id'] === 2 && $newLoan['returned_at'] === null);
$check('E1 echange reussi : invariant de stock OK', $invariantOk());

// --- E2 : emprunt d'un autre utilisateur -------------------------------------------
resetKitData($pdo);
$error = $throws(fn () => $service->swapItem(2, 1, 2));
$check('E2 emprunt d\'un autre utilisateur : refus metier', $error instanceof BusinessRuleViolation);
$check('E2 emprunt d\'un autre utilisateur : etat inchange', $returnedAt(1) === null && $stock(1) === 4 && $stock(2) === 1 && $loanCount() === 1);

// --- E3 : emprunt deja rendu ---------------------------------------------------------
resetKitData($pdo);
$service->swapItem(1, 1, 2);
$error = $throws(fn () => $service->swapItem(1, 1, 3));
$check('E3 emprunt deja rendu : refus metier', $error instanceof BusinessRuleViolation);
$check('E3 emprunt deja rendu : etat inchange par le second essai', $stock(3) === 1 && $stock(1) === 5 && $loanCount() === 2);

// --- E4 : meme materiel -----------------------------------------------------------------
resetKitData($pdo);
$error = $throws(fn () => $service->swapItem(1, 1, 1));
$check('E4 meme materiel : refus metier', $error instanceof BusinessRuleViolation);
$check('E4 meme materiel : etat inchange', $returnedAt(1) === null && $stock(1) === 4 && $loanCount() === 1);

// --- E5 : nouveau materiel indisponible -----------------------------------------------
resetKitData($pdo);
$service->borrow(2, 2);
$error = $throws(fn () => $service->swapItem(1, 1, 2));
$check('E5 materiel indisponible : refus metier', $error instanceof BusinessRuleViolation);
$check('E5 materiel indisponible : l\'emprunt reste en cours et les stocks sont inchanges', $returnedAt(1) === null && $stock(1) === 4 && $stock(2) === 0);
$check('E5 materiel indisponible : invariant de stock OK', $invariantOk());

// --- E6 : nouveau materiel inconnu ----------------------------------------------------
resetKitData($pdo);
$error = $throws(fn () => $service->swapItem(1, 1, 999));
$check('E6 materiel inconnu : refus metier', $error instanceof BusinessRuleViolation);
$check('E6 materiel inconnu : etat inchange', $returnedAt(1) === null && $stock(1) === 4 && $loanCount() === 1);

// --- E7 : identifiants invalides -------------------------------------------------------
$check('E7 utilisateur invalide : InvalidArgumentException', $throws(fn () => $service->swapItem(0, 1, 2)) instanceof InvalidArgumentException);
$check('E7 emprunt invalide : InvalidArgumentException', $throws(fn () => $service->swapItem(1, 0, 2)) instanceof InvalidArgumentException);
$check('E7 materiel invalide : InvalidArgumentException', $throws(fn () => $service->swapItem(1, 1, 0)) instanceof InvalidArgumentException);

// --- E8 : aucune transaction restee ouverte -------------------------------------------
$check('E8 aucune transaction restee ouverte apres les refus', !$pdo->inTransaction());

// --- E9 : point d'observation ----------------------------------------------------------
resetKitData($pdo);
$calls = 0;
$observed = new LoanService($items, $loans, $runner, static function () use (&$calls): void {
    $calls++;
});
$observed->swapItem(1, 1, 2);
$check('E9 point d\'observation : appele une fois apres le verrouillage de la premiere ligne', $calls === 1);

// --- E10 : deux echanges croises, deux processus --------------------------------------
$runCrosswise = static function () use ($pdo, $service): array {
    resetKitData($pdo);
    $loanA = $service->borrow(1, 3);
    $loanB = $service->borrow(2, 4);

    $dir = sys_get_temp_dir() . '/pret_epreuve_' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/setup.json", json_encode(['loanA' => $loanA, 'loanB' => $loanB]));

    $before = deadlockCount($pdo);
    $processes = [];
    foreach (['A', 'B'] as $name) {
        $processes[$name] = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $name, $dir],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', "{$dir}/out_{$name}.txt", 'w'],
                2 => ['file', "{$dir}/out_{$name}.txt", 'a'],
            ],
            $pipes
        );
    }

    $deadline = hrtime(true) + (int) round(GLOBAL_LIMIT * 1_000_000_000);
    $timedOut = false;
    while (true) {
        $running = false;
        foreach ($processes as $process) {
            if (is_resource($process) && proc_get_status($process)['running']) {
                $running = true;
            }
        }
        if (!$running) {
            break;
        }
        if (hrtime(true) > $deadline) {
            $timedOut = true;
            foreach ($processes as $process) {
                if (is_resource($process)) {
                    proc_terminate($process);
                }
            }
            break;
        }
        usleep(20000);
    }
    foreach ($processes as $process) {
        if (is_resource($process)) {
            proc_close($process);
        }
    }
    $after = deadlockCount($pdo);

    $results = [];
    $outputs = [];
    foreach (['A', 'B'] as $name) {
        $file = "{$dir}/result_{$name}.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $results[$name] = is_array($data) ? $data : ['outcome' => 'missing', 'detail' => ''];
        $outputs[$name] = is_file("{$dir}/out_{$name}.txt") ? trim((string) file_get_contents("{$dir}/out_{$name}.txt")) : '';
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);

    return ['results' => $results, 'timedOut' => $timedOut, 'before' => $before, 'after' => $after, 'outputs' => $outputs];
};

$run = $runCrosswise();
for ($attempt = 2; $attempt <= MAX_RUNS && hasSpuriousTimeout($run['results']); $attempt++) {
    echo 'Note : erreur 1205 du serveur de laboratoire (delai d\'attente depasse trop tot) ; E10 rejoue (essai ',
        $attempt, ' sur ', MAX_RUNS, ').', PHP_EOL;
    $run = $runCrosswise();
}
$results = $run['results'];
foreach (['A', 'B'] as $name) {
    if (!in_array($results[$name]['outcome'], ['committed', 'refused'], true)) {
        echo 'Processus ', $name, ' : ', $results[$name]['outcome'], ' (code ', var_export($results[$name]['code'] ?? null, true), ') ',
            $results[$name]['detail'] ?? '', PHP_EOL;
        if (($run['outputs'][$name] ?? '') !== '') {
            echo 'Sortie du processus ', $name, ' : ', $run['outputs'][$name], PHP_EOL;
        }
    }
}

echo 'E10 : echanges croises : A=', $results['A']['outcome'], ', B=', $results['B']['outcome'], PHP_EOL;
$check('E10 les deux processus se terminent', !$run['timedOut']);
$check('E10 Alice est validee, Bob est valide ou refuse (aucune erreur technique)', $results['A']['outcome'] === 'committed' && in_array($results['B']['outcome'], ['committed', 'refused'], true));
if ($run['before'] === null || $run['after'] === null) {
    echo 'SKIP  E10 aucun interblocage compte par le moteur (compteur Innodb_deadlocks indisponible)', PHP_EOL;
} else {
    $check('E10 aucun interblocage compte par le moteur', $run['after'] - $run['before'] === 0);
}
$check('E10 invariant de stock OK', $invariantOk());

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
