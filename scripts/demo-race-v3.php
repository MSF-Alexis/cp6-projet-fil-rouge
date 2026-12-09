<?php

declare(strict_types=1);

// scripts/demo-race-v3.php : rejoue l'activite 4 de l'etape 3 en UNE commande,
// sans manipulation manuelle de deux terminaux, avec un chronometrage de l'attente de Bob.
// Usage : php scripts/demo-race-v3.php [pauseAlice=15] [delaiAvantBob=3]
// A lancer apres une reinitialisation de la base (02_seed.sql).

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$pause = isset($argv[1]) && ctype_digit($argv[1]) ? (int) $argv[1] : 15;
$delay = isset($argv[2]) && ctype_digit($argv[2]) ? (int) $argv[2] : 3;

$php = PHP_BINARY;
$directory = __DIR__;
$borrowSlow = $directory . '/borrow-slow.php';
$showState = $directory . '/show-state.php';

$aliceOutput = tempnam(sys_get_temp_dir(), 'alice');
if ($aliceOutput === false) {
    fwrite(STDERR, 'Impossible de creer un fichier temporaire.' . PHP_EOL);
    exit(2);
}

echo "== Alice demarre (pause de {$pause} s apres le retrait du stock) ==", PHP_EOL;
$alice = proc_open(
    [$php, $borrowSlow, '1', '2', (string) $pause],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $aliceOutput, 'w'], 2 => ['file', $aliceOutput, 'a']],
    $pipes
);
if (!is_resource($alice)) {
    fwrite(STDERR, 'Impossible de lancer le processus d\'Alice.' . PHP_EOL);
    exit(2);
}

sleep($delay);

echo "== Bob demarre ({$delay} s apres Alice) ==", PHP_EOL;
$started = microtime(true);
$bobOutput = [];
exec(escapeshellarg($php) . ' ' . escapeshellarg($borrowSlow) . ' 2 2 0 2>&1', $bobOutput, $bobCode);
$waited = round(microtime(true) - $started, 1);

echo implode(PHP_EOL, $bobOutput), PHP_EOL;
echo "Bob a attendu {$waited} s (code de sortie {$bobCode}).", PHP_EOL, PHP_EOL;

$aliceCode = proc_close($alice);
echo "== Alice terminee (code de sortie {$aliceCode}) ==", PHP_EOL;
echo (string) file_get_contents($aliceOutput), PHP_EOL;
unlink($aliceOutput);

echo '== Etat final ==', PHP_EOL;
passthru(escapeshellarg($php) . ' ' . escapeshellarg($showState));
