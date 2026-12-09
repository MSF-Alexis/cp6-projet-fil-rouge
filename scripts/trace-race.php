<?php

declare(strict_types=1);

// scripts/trace-race.php : DIAGNOSTIC de LABORATOIRE. Rejoue la course Alice / Bob
// avec les memes requetes que le service v3, en horodatant chaque etape.
// Usage : php scripts/trace-race.php [pauseAlice=15] [delaiAvantBob=3]
// Prerequis : base reinitialisee (02_seed.sql), videoprojecteur a 1/1.
// Mode interne (ne pas lancer a la main) : php scripts/trace-race.php worker <nom> <userId> <itemId> <pause>

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

function stamp(): string
{
    $now = microtime(true);

    return date('H:i:s', (int) $now) . sprintf('.%03d', (int) (($now - floor($now)) * 1000));
}

if (($argv[1] ?? '') === 'worker') {
    [$who, $userId, $itemId, $pause] = [$argv[2], (int) $argv[3], (int) $argv[4], (int) $argv[5]];
    $log = static function (string $message) use ($who): void {
        echo stamp(), ' ', str_pad($who, 5), ' ', $message, PHP_EOL;
    };

    $log('processus demarre');
    $pdo = null;

    try {
        $pdo = require __DIR__ . '/../config/database.php';
        $log('connexion etablie');

        $pdo->beginTransaction();
        $log('transaction ouverte');

        $log('UPDATE stock : envoye');
        $update = $pdo->prepare(
            'UPDATE items SET available_quantity = available_quantity - 1 WHERE id = :id AND available_quantity > 0'
        );
        $update->execute(['id' => $itemId]);
        $log('UPDATE stock : termine, lignes modifiees = ' . $update->rowCount());

        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            $log('refus metier, transaction annulee');
            exit(1);
        }

        $log("pause de {$pause} s");
        sleep($pause);
        $log('fin de pause');

        $log('INSERT emprunt : envoye');
        $insert = $pdo->prepare('INSERT INTO loans (user_id, item_id) VALUES (:user_id, :item_id)');
        $insert->execute(['user_id' => $userId, 'item_id' => $itemId]);
        $log('INSERT emprunt : termine');

        $pdo->commit();
        $log('COMMIT fait');
        exit(0);
    } catch (Throwable $error) {
        $log('ERREUR : ' . $error->getMessage());
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
            $log('transaction annulee');
        }
        exit(1);
    }
}

$pause = isset($argv[1]) && ctype_digit($argv[1]) ? (int) $argv[1] : 15;
$delay = isset($argv[2]) && ctype_digit($argv[2]) ? (int) $argv[2] : 3;

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$item = $pdo->query('SELECT available_quantity FROM items WHERE id = 2')->fetch();
$active = (int) $pdo->query('SELECT COUNT(*) FROM loans WHERE item_id = 2 AND returned_at IS NULL')->fetchColumn();
$timeout = $pdo->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
unset($pdo);

if ($item === false || (int) $item['available_quantity'] !== 1 || $active !== 0) {
    fwrite(STDERR, 'Etat de depart inattendu : reinitialisez la base (02_seed.sql) avant ce script.' . PHP_EOL);
    exit(2);
}

echo "innodb_lock_wait_timeout = {$timeout} s", PHP_EOL;

$spawn = static function (string $who, int $userId, int $workerPause, string $file): mixed {
    return proc_open(
        [PHP_BINARY, __FILE__, 'worker', $who, (string) $userId, '2', (string) $workerPause],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $file, 'w'], 2 => ['file', $file, 'a']],
        $pipes
    );
};

$aliceFile = (string) tempnam(sys_get_temp_dir(), 'alice');
$bobFile = (string) tempnam(sys_get_temp_dir(), 'bob');

echo stamp(), ' parent lance Alice', PHP_EOL;
$alice = $spawn('Alice', 1, $pause, $aliceFile);
sleep($delay);
echo stamp(), ' parent lance Bob', PHP_EOL;
$bob = $spawn('Bob', 2, 0, $bobFile);

proc_close($bob);
echo stamp(), ' parent : Bob termine', PHP_EOL;
proc_close($alice);
echo stamp(), ' parent : Alice termine', PHP_EOL, PHP_EOL;

$lines = array_merge(
    file($aliceFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
    file($bobFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
);
sort($lines);
echo '== Journal fusionne ==', PHP_EOL, implode(PHP_EOL, $lines), PHP_EOL;

unlink($aliceFile);
unlink($bobFile);
