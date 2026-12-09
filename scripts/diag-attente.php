<?php

declare(strict_types=1);

// scripts/diag-attente.php : DIAGNOSTIC, independant du code du projet.
// Rejoue N fois la situation la plus simple : une session A verrouille une ligne, une session B
// demande le meme verrou et attend ; A modifie la ligne, attend, puis valide. On releve ce que
// recoit B (code d'erreur) et apres combien de millisecondes.
// Travaille UNIQUEMENT sur la base pret_test (ligne items.id = 3, creee par les scripts de validation).
// Usage : php scripts/diag-attente.php [essais=20] [attente_en_secondes=1.5]
// Mode interne : php scripts/diag-attente.php worker <dossier>

function connectDiag(): PDO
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
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'pret_test') {
        fwrite(STDERR, 'Base inattendue : arret avant toute ecriture.' . PHP_EOL);
        exit(2);
    }

    return $pdo;
}

if (($argv[1] ?? '') === 'worker') {
    $dir = (string) $argv[2];
    $result = ['outcome' => 'ok', 'code' => null, 'ms' => 0];
    $pdo = connectDiag();
    $pdo->beginTransaction();
    touch($dir . '/b_ready');
    $start = hrtime(true);
    try {
        $pdo->query('SELECT available_quantity FROM items WHERE id = 3 FOR UPDATE')->fetch();
    } catch (PDOException $error) {
        $result['code'] = (int) ($error->errorInfo[1] ?? 0);
        $result['outcome'] = 'erreur';
    }
    $result['ms'] = (int) round((hrtime(true) - $start) / 1_000_000);
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    file_put_contents($dir . '/b_result.json', json_encode($result));
    exit(0);
}

$runs = max(1, (int) ($argv[1] ?? 20));
$hold = max(0.1, (float) ($argv[2] ?? 1.5));

$pdo = connectDiag();
if ($pdo->query('SELECT COUNT(*) FROM items WHERE id = 3')->fetchColumn() < 1) {
    fwrite(STDERR, 'Ligne items.id = 3 absente : lancer d\'abord php scripts/validate-interblocage.php' . PHP_EOL);
    exit(2);
}

$summary = [];
$durations = [];
for ($i = 1; $i <= $runs; $i++) {
    $dir = sys_get_temp_dir() . '/pret_diag_' . bin2hex(random_bytes(4));
    mkdir($dir);

    $pdo->beginTransaction();
    $pdo->query('SELECT available_quantity FROM items WHERE id = 3 FOR UPDATE')->fetch();

    $process = proc_open(
        [PHP_BINARY, __FILE__, 'worker', $dir],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$dir}/out.txt", 'w'], 2 => ['file', "{$dir}/out.txt", 'a']],
        $pipes
    );
    $deadline = hrtime(true) + 5_000_000_000;
    while (!is_file($dir . '/b_ready') && hrtime(true) < $deadline) {
        usleep(5000);
    }
    usleep((int) round($hold * 1_000_000));

    $pdo->exec('UPDATE items SET version = version + 1 WHERE id = 3');
    $pdo->commit();

    if (is_resource($process)) {
        proc_close($process);
    }
    $file = $dir . '/b_result.json';
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    $key = is_array($data) ? ($data['outcome'] === 'ok' ? 'attente puis verrou obtenu' : 'erreur ' . $data['code']) : 'pas de resultat';
    $summary[$key] = ($summary[$key] ?? 0) + 1;
    $durations[$key][] = is_array($data) ? (int) $data['ms'] : 0;

    foreach (glob($dir . '/*') ?: [] as $leftover) {
        unlink($leftover);
    }
    rmdir($dir);
}

echo "Attente de A avant commit : {$hold} s ; essais : {$runs} ; delai serveur : ",
    $pdo->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn(), ' s', PHP_EOL;
foreach ($summary as $key => $count) {
    echo str_pad($key, 30), $count, ' fois ; duree min ', min($durations[$key]), ' ms, max ', max($durations[$key]), ' ms', PHP_EOL;
}
