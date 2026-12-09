<?php

declare(strict_types=1);

// incident.php : OUTIL FORMATEUR de l'etape 6 (ne pas distribuer aux apprenants).
// Injecte ou retire un defaut dans le projet, exporte une copie defectueuse, et verifie
// que la suite de tests detecte (ou ne detecte pas) chaque defaut comme prevu.
//
// Usage :
//   php incident.php list
//   php incident.php status  [--racine=CHEMIN]
//   php incident.php inject N [--racine=CHEMIN]
//   php incident.php restore [N] [--racine=CHEMIN]
//   php incident.php export N DESTINATION [--racine=CHEMIN]
//   php incident.php check [N] [--racine=CHEMIN]
// --racine : racine du projet (defaut : dossier courant).
//
// "check" et "export" travaillent sur une COPIE du projet (le fichier incident.php lui-meme
// n'est jamais copie, meme s'il se trouve dans scripts/). "check" utilise la base pret_test
// via les scripts de validation : aucune autre session ne doit l'utiliser pendant ce temps.

const SCRIPT_LIMIT = 120.0;
const TOOL_NAME = 'incident.php';

$incidents = [
    1 => [
        'titre' => 'Kit : ordre d\'acces supprime',
        'fichier' => 'public/src/Service/LoanService.php',
        'ancien' => "        \$ordered = \$itemIds;\n        sort(\$ordered);\n",
        'nouveau' => "        \$ordered = \$itemIds;\n",
        'attendu' => 'detecte',
    ],
    2 => [
        'titre' => 'Liste des emprunts sans filtre utilisateur',
        'fichier' => 'public/src/Dao/LoanDao.php',
        'ancien' => "             WHERE l.user_id = :user_id\n             ORDER BY l.id'\n        );\n        \$statement->execute(['user_id' => \$userId]);",
        'nouveau' => "             ORDER BY l.id'\n        );\n        \$statement->execute();",
        'attendu' => 'silencieux',
    ],
    3 => [
        'titre' => 'Reprise trop large (1205 rejouee)',
        'fichier' => 'public/src/Db/TransactionRunner.php',
        'ancien' => 'private const RETRYABLE_CODES = [1213, 1020];',
        'nouveau' => 'private const RETRYABLE_CODES = [1213, 1020, 1205];',
        'attendu' => 'detecte',
    ],
];

$baseSuite = [
    'validate-v2.php',
    'validate-v3.php',
    'validate-concurrence.php',
    'validate-v4.php',
    'validate-v5.php',
    'validate-interblocage.php',
];

/** Remplace $from par $to si $from apparait exactement une fois (fins de ligne LF ou CRLF). */
function replaceOnce(string $content, string $from, string $to): ?string
{
    foreach ([false, true] as $crlf) {
        $a = $crlf ? str_replace("\n", "\r\n", $from) : $from;
        $b = $crlf ? str_replace("\n", "\r\n", $to) : $to;
        if (substr_count($content, $a) === 1) {
            return str_replace($a, $b, $content);
        }
    }

    return null;
}

/** @param array<string, string> $incident */
function stateOf(string $root, array $incident): string
{
    $file = $root . '/' . $incident['fichier'];
    if (!is_file($file)) {
        return 'fichier absent';
    }
    $content = (string) file_get_contents($file);
    if (replaceOnce($content, $incident['ancien'], $incident['nouveau']) !== null) {
        return 'sain';
    }
    if (replaceOnce($content, $incident['nouveau'], $incident['ancien']) !== null) {
        return 'defaut injecte';
    }

    return 'etat inconnu (fichier different de la reference)';
}

/** @param array<string, string> $incident */
function applyIncident(string $root, array $incident, bool $inject): bool
{
    $file = $root . '/' . $incident['fichier'];
    $content = (string) file_get_contents($file);
    $result = $inject
        ? replaceOnce($content, $incident['ancien'], $incident['nouveau'])
        : replaceOnce($content, $incident['nouveau'], $incident['ancien']);
    if ($result === null) {
        return false;
    }
    file_put_contents($file, $result);

    return true;
}

function copyProject(string $from, string $to): void
{
    mkdir($to, 0777, true);
    foreach (['public', 'scripts', 'config', 'vendor'] as $directory) {
        if (!is_dir($from . '/' . $directory)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from . '/' . $directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        mkdir($to . '/' . $directory, 0777, true);
        foreach ($iterator as $entry) {
            $relative = substr($entry->getPathname(), strlen($from) + 1);
            if ($entry->isDir()) {
                mkdir($to . '/' . $relative, 0777, true);
            } elseif ($entry->getFilename() !== TOOL_NAME) {
                copy($entry->getPathname(), $to . '/' . $relative);
            }
        }
    }
    foreach (['composer.json', 'composer.lock'] as $file) {
        if (is_file($from . '/' . $file)) {
            copy($from . '/' . $file, $to . '/' . $file);
        }
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

/** Retourne le code de sortie du script (ou -1 si le delai est depasse). */
function runScript(string $directory, string $script): int
{
    $process = proc_open(
        [PHP_BINARY, 'scripts/' . $script],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $directory
    );
    if (!is_resource($process)) {
        return -1;
    }
    $deadline = hrtime(true) + (int) round(SCRIPT_LIMIT * 1_000_000_000);
    while (true) {
        // Le code de sortie n'est valide que lors du premier appel qui constate la fin.
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        if (hrtime(true) > $deadline) {
            proc_terminate($process);
            proc_close($process);

            return -1;
        }
        usleep(50000);
    }
    proc_close($process);

    return (int) $status['exitcode'];
}

/**
 * Lance une liste de scripts dans $directory et retourne les noms de ceux qui echouent.
 *
 * @param list<string> $scripts
 * @return list<string>
 */
function failingScripts(string $directory, array $scripts): array
{
    $failing = [];
    foreach ($scripts as $script) {
        if (!is_file($directory . '/scripts/' . $script)) {
            continue;
        }
        if (runScript($directory, $script) !== 0) {
            $failing[] = $script;
        }
    }

    return $failing;
}

// --- Programme principal -------------------------------------------------------
if (PHP_SAPI !== 'cli') {
    exit('Cet outil se lance en ligne de commande.' . PHP_EOL);
}

$arguments = array_slice($argv, 1);
$root = getcwd() ?: '.';
$rest = [];
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--racine=')) {
        $root = substr($argument, strlen('--racine='));
    } else {
        $rest[] = $argument;
    }
}
$root = rtrim($root, '/\\');
$command = $rest[0] ?? 'list';
$number = isset($rest[1]) && ctype_digit($rest[1]) ? (int) $rest[1] : null;

if ($number !== null && !isset($incidents[$number])) {
    fwrite(STDERR, 'Incident inconnu : ' . $number . PHP_EOL);
    exit(2);
}

switch ($command) {
    case 'list':
        foreach ($incidents as $id => $incident) {
            echo 'INC-', $id, ' : ', $incident['titre'], ' (', $incident['fichier'], ') - ',
                $incident['attendu'] === 'silencieux' ? 'silencieux : la suite de base reste verte' : 'detecte par la suite de base', PHP_EOL;
        }
        exit(0);

    case 'status':
        foreach ($incidents as $id => $incident) {
            echo 'INC-', $id, ' : ', stateOf($root, $incident), PHP_EOL;
        }
        exit(0);

    case 'inject':
        if ($number === null) {
            fwrite(STDERR, 'Usage : php incident.php inject N' . PHP_EOL);
            exit(2);
        }
        if (stateOf($root, $incidents[$number]) !== 'sain') {
            fwrite(STDERR, 'INC-' . $number . ' : etat ' . stateOf($root, $incidents[$number]) . ' ; injection refusee.' . PHP_EOL);
            exit(1);
        }
        applyIncident($root, $incidents[$number], true);
        echo 'INC-', $number, ' injecte dans ', $incidents[$number]['fichier'], PHP_EOL;
        exit(0);

    case 'restore':
        $targets = $number !== null ? [$number] : array_keys($incidents);
        $status = 0;
        foreach ($targets as $id) {
            $state = stateOf($root, $incidents[$id]);
            if ($state === 'defaut injecte') {
                applyIncident($root, $incidents[$id], false);
                echo 'INC-', $id, ' restaure', PHP_EOL;
            } elseif ($state === 'sain') {
                echo 'INC-', $id, ' deja sain', PHP_EOL;
            } else {
                fwrite(STDERR, 'INC-' . $id . ' : etat ' . $state . ' ; restauration refusee.' . PHP_EOL);
                $status = 1;
            }
        }
        exit($status);

    case 'export':
        $destination = $rest[2] ?? null;
        if ($number === null || $destination === null) {
            fwrite(STDERR, 'Usage : php incident.php export N DESTINATION' . PHP_EOL);
            exit(2);
        }
        if (file_exists($destination)) {
            fwrite(STDERR, 'La destination existe deja : ' . $destination . PHP_EOL);
            exit(1);
        }
        copyProject($root, $destination);
        if (stateOf($destination, $incidents[$number]) !== 'sain' || !applyIncident($destination, $incidents[$number], true)) {
            removeTree($destination);
            fwrite(STDERR, 'Le projet n\'est pas dans l\'etat de reference : export annule.' . PHP_EOL);
            exit(1);
        }
        echo 'Copie avec INC-', $number, ' exportee dans ', $destination, PHP_EOL;
        exit(0);

    case 'check':
        $targets = $number !== null ? [$number] : array_keys($incidents);
        $hasIncidentTest = is_file($root . '/scripts/validate-incident.php');
        $allOk = true;

        $control = sys_get_temp_dir() . '/pret_incident_' . bin2hex(random_bytes(4));
        copyProject($root, $control);
        $controlFailing = failingScripts($control, array_merge($baseSuite, $hasIncidentTest ? ['validate-incident.php'] : []));
        removeTree($control);
        echo 'Controle (projet sain) : ', $controlFailing === [] ? 'tout passe' : 'ECHEC : ' . implode(', ', $controlFailing), PHP_EOL;
        if ($controlFailing !== []) {
            echo 'Le projet doit etre sain avant de verifier les incidents.', PHP_EOL;
            exit(1);
        }

        foreach ($targets as $id) {
            $incident = $incidents[$id];
            $copy = sys_get_temp_dir() . '/pret_incident_' . bin2hex(random_bytes(4));
            copyProject($root, $copy);
            if (!applyIncident($copy, $incident, true)) {
                removeTree($copy);
                echo 'INC-', $id, ' : projet different de la reference, verification impossible', PHP_EOL;
                $allOk = false;
                continue;
            }
            $baseFailing = failingScripts($copy, $baseSuite);
            $incidentFailing = $hasIncidentTest ? failingScripts($copy, ['validate-incident.php']) : [];
            removeTree($copy);

            if ($incident['attendu'] === 'detecte') {
                $ok = $baseFailing !== [];
                $message = $ok ? 'detecte par ' . implode(', ', $baseFailing) : 'NON DETECTE par la suite de base';
            } else {
                $silent = $baseFailing === [];
                $caught = $incidentFailing !== [];
                $ok = $silent && (!$hasIncidentTest || $caught);
                $message = ($silent ? 'silencieux pour la suite de base' : 'detecte par la suite de base (inattendu : ' . implode(', ', $baseFailing) . ')')
                    . ($hasIncidentTest ? ($caught ? ' ; detecte par validate-incident.php' : ' ; NON detecte par validate-incident.php') : ' ; aucun test d\'incident present');
            }
            echo 'INC-', $id, ' : ', $incident['titre'], ' -> ', $message, $ok ? '' : '  [ECART]', PHP_EOL;
            $allOk = $allOk && $ok;
        }

        exit($allOk ? 0 : 1);

    default:
        fwrite(STDERR, 'Commande inconnue : ' . $command . PHP_EOL);
        exit(2);
}
