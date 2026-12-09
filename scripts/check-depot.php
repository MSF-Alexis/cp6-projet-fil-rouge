<?php

declare(strict_types=1);

// check-depot.php : OUTIL FORMATEUR de l'etape 7 (ne pas distribuer aux apprenants).
// Rejoue la suite complete sur le depot d'un apprenant et calcule la partie AUTOMATIQUE
// de la grille d'evaluation (40 points). Il n'ecrit rien dans le depot.
//
// Usage :
//   php check-depot.php [--racine=CHEMIN] [--essais=N] [--json]
// --racine : racine du depot de l'apprenant (defaut : dossier courant).
// --essais : nombre maximal d'executions des deux scripts a DEUX PROCESSUS
//            (validate-interblocage.php et validate-epreuve.php). Defaut : 1.
//            Un script qui echoue puis reussit est signale "instable" : lire ses echecs avant
//            de decider si l'apprenant est en cause.
//
// Travaille avec la base pret_test (via les scripts de validation) : aucune autre session
// ne doit l'utiliser pendant l'execution.
//
// Bareme automatique :
//   - 10 points : suite complete verte (v2, v3, concurrence, v4, v5, interblocage, incident)
//   - 20 points : verifications E1 a E9 de validate-epreuve.php (proportionnel, sur 21)
//   - 10 points : verifications E10 (echanges croises) ; 5 points si seul le compteur
//                 d'interblocages est indisponible (verification manuelle requise)

const SCRIPT_LIMIT = 180.0;
const EXPECTED_E1_TO_E9 = 21;
const EXPECTED_E10_LINES = 4;

$suite = [
    'validate-v2.php',
    'validate-v3.php',
    'validate-concurrence.php',
    'validate-v4.php',
    'validate-v5.php',
    'validate-interblocage.php',
    'validate-incident.php',
];
$twoProcessScripts = ['validate-interblocage.php', 'validate-epreuve.php'];

/** @return array{code: int, output: string} */
function runAndCapture(string $directory, string $script): array
{
    $file = tempnam(sys_get_temp_dir(), 'depot');
    if ($file === false) {
        return ['code' => -1, 'output' => ''];
    }
    $process = proc_open(
        [PHP_BINARY, 'scripts/' . $script],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $file, 'w'], 2 => ['file', $file, 'a']],
        $pipes,
        $directory
    );
    if (!is_resource($process)) {
        unlink($file);

        return ['code' => -1, 'output' => ''];
    }

    $deadline = hrtime(true) + (int) round(SCRIPT_LIMIT * 1_000_000_000);
    $code = -1;
    while (true) {
        // Le code de sortie n'est valide que lors du premier appel qui constate la fin.
        $status = proc_get_status($process);
        if (!$status['running']) {
            $code = (int) $status['exitcode'];
            break;
        }
        if (hrtime(true) > $deadline) {
            proc_terminate($process);
            break;
        }
        usleep(50000);
    }
    proc_close($process);

    $output = (string) file_get_contents($file);
    unlink($file);

    return ['code' => $code, 'output' => $output];
}

/** @return array{pass: int, fail: int, skip: int, lines: list<string>} */
function countLines(string $output, string $labelPattern = '/./'): array
{
    $count = ['pass' => 0, 'fail' => 0, 'skip' => 0, 'lines' => []];
    foreach (preg_split('/\R/', $output) ?: [] as $line) {
        if (preg_match('/^(PASS|FAIL|SKIP)  (.*)$/', $line, $match) !== 1 || preg_match($labelPattern, $match[2]) !== 1) {
            continue;
        }
        $count[strtolower($match[1])]++;
        $count['lines'][] = $line;
    }

    return $count;
}

/** @return array{run: array{code: int, output: string}, green: bool, attempts: int, failures: list<string>} */
function runScript(string $directory, string $script, int $maxAttempts): array
{
    $failures = [];
    $attempts = 0;
    $run = ['code' => -1, 'output' => ''];
    $green = false;
    while ($attempts < $maxAttempts && !$green) {
        $attempts++;
        $run = runAndCapture($directory, $script);
        $lines = countLines($run['output']);
        $green = $run['code'] === 0 && $lines['fail'] === 0 && $lines['pass'] > 0;
        if (!$green && $failures === []) {
            foreach ($lines['lines'] as $line) {
                if (str_starts_with($line, 'FAIL')) {
                    $failures[] = $line;
                }
            }
            if ($failures === []) {
                $failures[] = 'Aucune ligne FAIL : code de sortie ' . $run['code'] . ', ' . trim(substr($run['output'], 0, 300));
            }
        }
    }

    return ['run' => $run, 'green' => $green, 'attempts' => $attempts, 'failures' => $failures];
}

if (PHP_SAPI !== 'cli') {
    exit('Cet outil se lance en ligne de commande.' . PHP_EOL);
}

$root = getcwd() ?: '.';
$asJson = false;
$maxAttemptsTwoProcess = 1;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--racine=')) {
        $root = substr($argument, strlen('--racine='));
    } elseif (str_starts_with($argument, '--essais=')) {
        $maxAttemptsTwoProcess = max(1, (int) substr($argument, strlen('--essais=')));
    } elseif ($argument === '--json') {
        $asJson = true;
    }
}
$root = rtrim($root, '/\\');

if (!is_file($root . '/vendor/autoload.php') || !is_dir($root . '/scripts')) {
    fwrite(STDERR, 'Racine de depot invalide : ' . $root . PHP_EOL);
    exit(2);
}

$report = [];
$allFailures = [];
$suiteGreen = true;
foreach ($suite as $script) {
    if (!is_file($root . '/scripts/' . $script)) {
        $report[$script] = ['etat' => 'ABSENT', 'pass' => 0, 'fail' => 0, 'skip' => 0, 'essais' => 0];
        $suiteGreen = false;
        continue;
    }
    $attemptsAllowed = in_array($script, $twoProcessScripts, true) ? $maxAttemptsTwoProcess : 1;
    $result = runScript($root, $script, $attemptsAllowed);
    $lines = countLines($result['run']['output']);
    $etat = $result['green'] ? ($result['attempts'] > 1 ? 'instable' : 'vert') : 'ROUGE';
    $report[$script] = [
        'etat' => $etat,
        'pass' => $lines['pass'],
        'fail' => $lines['fail'],
        'skip' => $lines['skip'],
        'essais' => $result['attempts'],
    ];
    if ($result['failures'] !== []) {
        $allFailures[$script] = $result['failures'];
    }
    $suiteGreen = $suiteGreen && $result['green'];
}

$epreuve = ['etat' => 'ABSENT', 'pass' => 0, 'fail' => 0, 'skip' => 0, 'essais' => 0];
$passE19 = 0;
$passE10 = 0;
$skipE10 = 0;
if (is_file($root . '/scripts/validate-epreuve.php')) {
    $result = runScript($root, 'validate-epreuve.php', $maxAttemptsTwoProcess);
    $output = $result['run']['output'];
    $all = countLines($output);
    $passE19 = countLines($output, '/^E[1-9] /')['pass'];
    $e10 = countLines($output, '/^E10 /');
    $passE10 = $e10['pass'];
    $skipE10 = $e10['skip'];
    $epreuve = [
        'etat' => $result['green'] ? ($result['attempts'] > 1 ? 'instable' : 'vert') : 'ROUGE',
        'pass' => $all['pass'],
        'fail' => $all['fail'],
        'skip' => $all['skip'],
        'essais' => $result['attempts'],
    ];
    if ($result['failures'] !== []) {
        $allFailures['validate-epreuve.php'] = $result['failures'];
    }
}
$report['validate-epreuve.php'] = $epreuve;

$pointsSuite = $suiteGreen ? 10 : 0;
$pointsE19 = (int) round(20 * min($passE19, EXPECTED_E1_TO_E9) / EXPECTED_E1_TO_E9);
if ($passE10 >= EXPECTED_E10_LINES) {
    $pointsE10 = 10;
    $note = '';
} elseif ($passE10 === EXPECTED_E10_LINES - 1 && $skipE10 === 1) {
    $pointsE10 = 5;
    $note = 'Compteur d\'interblocages indisponible : verifier manuellement l\'absence d\'interblocage.';
} else {
    $pointsE10 = 0;
    $note = '';
}
$total = $pointsSuite + $pointsE19 + $pointsE10;

if ($asJson) {
    echo json_encode([
        'racine' => $root,
        'scripts' => $report,
        'echecs' => $allFailures,
        'points' => ['suite' => $pointsSuite, 'e1_e9' => $pointsE19, 'e10' => $pointsE10, 'total' => $total],
        'note' => $note,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

echo 'Depot : ', $root, PHP_EOL, PHP_EOL;
echo str_pad('script', 30), str_pad('etat', 10), str_pad('PASS', 6), str_pad('FAIL', 6), str_pad('SKIP', 6), 'essais', PHP_EOL;
foreach ($report as $script => $line) {
    echo str_pad($script, 30), str_pad($line['etat'], 10), str_pad((string) $line['pass'], 6),
        str_pad((string) $line['fail'], 6), str_pad((string) $line['skip'], 6), $line['essais'], PHP_EOL;
}

if ($allFailures !== []) {
    echo PHP_EOL, 'Echecs releves (premiere execution en echec de chaque script) :', PHP_EOL;
    foreach ($allFailures as $script => $lines) {
        echo '  ', $script, PHP_EOL;
        foreach (array_slice($lines, 0, 10) as $line) {
            echo '    ', $line, PHP_EOL;
        }
    }
}

echo PHP_EOL, 'Points automatiques :', PHP_EOL;
echo '  Suite complete verte      ', $pointsSuite, ' / 10', PHP_EOL;
echo '  Epreuve E1 a E9           ', $pointsE19, ' / 20  (', $passE19, ' sur ', EXPECTED_E1_TO_E9, ')', PHP_EOL;
echo '  Epreuve E10 (concurrence) ', $pointsE10, ' / 10', PHP_EOL;
echo '  Total automatique         ', $total, ' / 40', PHP_EOL;
if ($note !== '') {
    echo PHP_EOL, $note, PHP_EOL;
}
exit(0);
