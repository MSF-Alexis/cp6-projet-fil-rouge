<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\LoanService;

// scripts/validate-interblocage.php : interblocages REELS, rejoues automatiquement.
// Deux processus travailleurs (Alice = A, Bob = B) se synchronisent par fichiers-signaux :
// l'ordre des etapes est impose, aucune duree d'attente n'est mesuree.
//   D1 : ordre demande (A : webcam puis casque ; B : casque puis webcam) -> interblocage.
//   D2 : borrowKit, ordre d'acces fixe -> pas d'interblocage.
//   D3 : ordre demande + reprise bornee -> la victime rejoue, puis reste refusee (stock).
// Travaille UNIQUEMENT sur la base pret_test.
// Un 1205 isole du serveur de laboratoire fait rejouer le scenario (3 essais au plus).
// Usage : php scripts/validate-interblocage.php [D1|D2|D3|all]
// Mode interne : php scripts/validate-interblocage.php worker <scenario> <A|B> <dossier>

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

function runWorker(string $scenario, string $name, string $dir): int
{
    $other = $name === 'A' ? 'B' : 'A';
    $userId = $name === 'A' ? 1 : 2;
    // Alice demande la webcam (3) puis le casque (4) ; Bob le casque puis la webcam.
    $requested = $name === 'A' ? [3, 4] : [4, 3];

    $result = ['outcome' => 'error', 'code' => null, 'attempts' => 0, 'hookCalls' => 0, 'detail' => ''];
    $attempts = 0;
    $hookCalls = 0;
    $pdo = null;

    try {
        $pdo = connectTest();
        $items = new ItemDao($pdo);
        $loans = new LoanDao($pdo);
        $runner = new TransactionRunner($pdo);

        $takeOne = static function (int $itemId) use ($items, $loans, $userId): void {
            if ($items->decrementAvailableIfPositive($itemId) !== 1) {
                throw new BusinessRuleViolation('Aucune unite disponible.');
            }
            $loans->create($userId, $itemId);
        };

        if ($scenario === 'D1') {
            $pdo->beginTransaction();
            $takeOne($requested[0]);
            signal($dir, "ready_{$name}");
            if (!waitFor($dir, "ready_{$other}", SYNC_WAIT)) {
                throw new RuntimeException('synchronisation impossible');
            }
            $takeOne($requested[1]);
            $pdo->commit();
        } elseif ($scenario === 'D2') {
            $hook = static function () use ($dir, $name, $other, &$hookCalls): void {
                $hookCalls++;
                signal($dir, "holds_{$name}");
                waitFor($dir, "holds_{$other}", HOLD_WAIT);
            };
            $service = new LoanService($items, $loans, $runner, $hook);
            signal($dir, "start_{$name}");
            if (!waitFor($dir, "start_{$other}", SYNC_WAIT)) {
                throw new RuntimeException('synchronisation impossible');
            }
            $service->borrowKit($userId, $requested);
        } elseif ($scenario === 'D3') {
            $runner->runWithRetry(function () use (&$attempts, $takeOne, $requested, $dir, $name, $other): void {
                $attempts++;
                $takeOne($requested[0]);
                if ($attempts === 1) {
                    signal($dir, "ready_{$name}");
                    if (!waitFor($dir, "ready_{$other}", SYNC_WAIT)) {
                        throw new RuntimeException('synchronisation impossible');
                    }
                }
                $takeOne($requested[1]);
            }, 5);
        } else {
            throw new RuntimeException('scenario inconnu');
        }

        $result['outcome'] = 'committed';
    } catch (BusinessRuleViolation $error) {
        $result['outcome'] = 'refused';
        $result['detail'] = $error->getMessage();
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (PDOException $error) {
        $code = (int) ($error->errorInfo[1] ?? 0);
        $result['outcome'] = $code === 1213 ? 'deadlock' : 'error';
        $result['code'] = $code;
        $result['detail'] = $error->getMessage();
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } catch (Throwable $error) {
        $result['detail'] = $error::class . ' : ' . $error->getMessage();
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    $result['attempts'] = $attempts;
    $result['hookCalls'] = $hookCalls;
    file_put_contents("{$dir}/result_{$name}.json", json_encode($result));

    return 0;
}

if (($argv[1] ?? '') === 'worker') {
    exit(runWorker((string) $argv[2], (string) $argv[3], (string) $argv[4]));
}

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$only = strtoupper($argv[1] ?? 'ALL');
if (!in_array($only, ['D1', 'D2', 'D3', 'ALL'], true)) {
    fwrite(STDERR, 'Usage : php scripts/validate-interblocage.php [D1|D2|D3|all]' . PHP_EOL);
    exit(2);
}

$pdo = connectTest();

$failures = 0;
$total = 0;

$check = static function (string $label, bool $condition) use (&$failures, &$total): void {
    $total++;
    if (!$condition) {
        $failures++;
    }
    echo ($condition ? 'PASS  ' : 'FAIL  '), $label, PHP_EOL;
};

$checkDeadlocks = static function (string $label, ?int $before, ?int $after, int $expected) use ($check): void {
    if ($before === null || $after === null) {
        echo 'SKIP  ', $label, ' (compteur Innodb_deadlocks indisponible)', PHP_EOL;

        return;
    }
    $check($label, $after - $before === $expected);
};

$stock = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT available_quantity FROM items WHERE id = {$itemId}")
    ->fetchColumn();

$loanCountForItem = static fn (int $itemId): int => (int) $pdo
    ->query("SELECT COUNT(*) FROM loans WHERE item_id = {$itemId}")
    ->fetchColumn();

$invariantOk = static fn (): bool => $pdo->query(
    'SELECT i.id FROM items i
     LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
     GROUP BY i.id, i.total_quantity, i.available_quantity
     HAVING CAST(i.available_quantity AS SIGNED) <> CAST(i.total_quantity AS SIGNED) - COUNT(l.id)'
)->fetchAll() === [];

/** @return array{results: array<string, array<string, mixed>>, timedOut: bool, before: ?int, after: ?int} */
$runScenarioOnce = static function (string $scenario) use ($pdo): array {
    resetKitData($pdo);
    $dir = sys_get_temp_dir() . '/pret_sync_' . bin2hex(random_bytes(4));
    mkdir($dir);

    $before = deadlockCount($pdo);
    $processes = [];
    foreach (['A', 'B'] as $name) {
        $processes[$name] = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $scenario, $name, $dir],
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
    foreach (['A', 'B'] as $name) {
        $file = "{$dir}/result_{$name}.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $results[$name] = is_array($data) ? $data : ['outcome' => 'missing', 'attempts' => 0, 'hookCalls' => 0];
    }
    $outputs = [];
    foreach (['A', 'B'] as $name) {
        $outputs[$name] = is_file("{$dir}/out_{$name}.txt") ? trim((string) file_get_contents("{$dir}/out_{$name}.txt")) : '';
    }

    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);

    return ['results' => $results, 'timedOut' => $timedOut, 'before' => $before, 'after' => $after, 'outputs' => $outputs];
};

$runScenario = static function (string $scenario) use ($runScenarioOnce): array {
    $run = $runScenarioOnce($scenario);
    for ($attempt = 2; $attempt <= MAX_RUNS && hasSpuriousTimeout($run['results']); $attempt++) {
        echo 'Note : erreur 1205 du serveur de laboratoire (delai d\'attente depasse trop tot) ; scenario rejoue (essai ',
            $attempt, ' sur ', MAX_RUNS, ').', PHP_EOL;
        $run = $runScenarioOnce($scenario);
    }
    foreach (['A', 'B'] as $name) {
        $outcome = $run['results'][$name]['outcome'];
        if ($outcome === 'missing' || $outcome === 'error') {
            echo 'Processus ', $name, ' : ', $outcome, ' (code ', var_export($run['results'][$name]['code'] ?? null, true), ') ',
                $run['results'][$name]['detail'] ?? '', PHP_EOL;
            if (($run['outputs'][$name] ?? '') !== '') {
                echo 'Sortie du processus ', $name, ' : ', $run['outputs'][$name], PHP_EOL;
            }
        }
    }

    return $run;
};

$outcomes = static function (array $run): array {
    $list = [$run['results']['A']['outcome'], $run['results']['B']['outcome']];
    sort($list);

    return $list;
};

if ($only === 'D1' || $only === 'ALL') {
    $run = $runScenario('D1');
    echo 'D1 : Alice (webcam puis casque) et Bob (casque puis webcam) : A=', $run['results']['A']['outcome'],
        ', B=', $run['results']['B']['outcome'], PHP_EOL;
    $check('D1 les deux processus se terminent (pas de blocage definitif)', !$run['timedOut']);
    $check('D1 une transaction est validee, l\'autre est la victime de l\'interblocage', $outcomes($run) === ['committed', 'deadlock']);
    $victim = $run['results']['A']['outcome'] === 'deadlock' ? 'A' : 'B';
    $check('D1 la victime recoit l\'erreur 1213', ($run['results'][$victim]['code'] ?? null) === 1213);
    $checkDeadlocks('D1 le moteur compte exactement un interblocage', $run['before'], $run['after'], 1);
    $check('D1 une seule transaction a ecrit : webcam a 0, casque a 1', $stock(3) === 0 && $stock(4) === 1);
    $check('D1 un emprunt par materiel (celui de la transaction validee)', $loanCountForItem(3) === 1 && $loanCountForItem(4) === 1);
    $check('D1 invariant de stock OK', $invariantOk());
}

if ($only === 'D2' || $only === 'ALL') {
    $run = $runScenario('D2');
    echo 'D2 : borrowKit avec ordre d\'acces fixe : A=', $run['results']['A']['outcome'],
        ', B=', $run['results']['B']['outcome'], PHP_EOL;
    $check('D2 les deux processus se terminent', !$run['timedOut']);
    $check('D2 un kit est emprunte, l\'autre est refuse (stock), sans erreur technique', $outcomes($run) === ['committed', 'refused']);
    $checkDeadlocks('D2 aucun interblocage compte par le moteur', $run['before'], $run['after'], 0);
    $check('D2 un seul processus a atteint le premier verrou (l\'autre attendait)', ($run['results']['A']['hookCalls'] + $run['results']['B']['hookCalls']) === 1);
    $check('D2 webcam a 0, casque a 1, un emprunt par materiel', $stock(3) === 0 && $stock(4) === 1 && $loanCountForItem(3) === 1 && $loanCountForItem(4) === 1);
    $check('D2 invariant de stock OK', $invariantOk());
}

if ($only === 'D3' || $only === 'ALL') {
    $run = $runScenario('D3');
    echo 'D3 : ordre demande avec reprise bornee : A=', $run['results']['A']['outcome'],
        ' (essais ', $run['results']['A']['attempts'], '), B=', $run['results']['B']['outcome'],
        ' (essais ', $run['results']['B']['attempts'], ')', PHP_EOL;
    $check('D3 les deux processus se terminent', !$run['timedOut']);
    $check('D3 une transaction est validee, l\'autre est refusee apres reprise', $outcomes($run) === ['committed', 'refused']);
    $winner = $run['results']['A']['outcome'] === 'committed' ? 'A' : 'B';
    $loser = $winner === 'A' ? 'B' : 'A';
    $check('D3 la gagnante n\'a eu besoin que d\'un essai', ($run['results'][$winner]['attempts'] ?? 0) === 1);
    $check('D3 la victime a rejoue au moins une fois', ($run['results'][$loser]['attempts'] ?? 0) >= 2);
    $checkDeadlocks('D3 le moteur compte exactement un interblocage', $run['before'], $run['after'], 1);
    $check('D3 webcam a 0, casque a 1, un emprunt par materiel', $stock(3) === 0 && $stock(4) === 1 && $loanCountForItem(3) === 1 && $loanCountForItem(4) === 1);
    $check('D3 invariant de stock OK', $invariantOk());
}

echo PHP_EOL, "{$total} verifications, {$failures} echec(s).", PHP_EOL;
exit($failures === 0 ? 0 : 1);
