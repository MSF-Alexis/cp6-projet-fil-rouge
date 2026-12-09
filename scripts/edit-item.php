<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;
use PretMateriel\Exception\BusinessRuleViolation;
use PretMateriel\Service\ItemService;

// scripts/edit-item.php : correction de la fiche d'un materiel.
// Usage : php scripts/edit-item.php <itemId> <versionAttendue> "<libelle>" "<categorie>" [--sans-version]
// --sans-version : ecriture SANS controle de version (demonstration de l'ecrasement).

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_values(array_filter(
    array_slice($argv, 1),
    static fn (string $argument): bool => !str_starts_with($argument, '--')
));
$withoutVersion = in_array('--sans-version', $argv, true);

if (count($arguments) !== 4 || !ctype_digit($arguments[0]) || !ctype_digit($arguments[1])) {
    fwrite(STDERR, 'Usage : php scripts/edit-item.php <itemId> <versionAttendue> "<libelle>" "<categorie>" [--sans-version]' . PHP_EOL);
    exit(2);
}

[$itemId, $expectedVersion] = [(int) $arguments[0], (int) $arguments[1]];
[$label, $category] = [$arguments[2], $arguments[3]];

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$items = new ItemDao($pdo);
$service = new ItemService($items);
$status = 0;

try {
    if ($withoutVersion) {
        $changed = $items->updateDetails($itemId, $label, $category);
        echo "Fiche ecrite sans controle de version ({$changed} ligne).", PHP_EOL;
    } else {
        $service->correctDetails($itemId, $label, $category, $expectedVersion);
        echo 'Fiche corrigee.', PHP_EOL;
    }
} catch (BusinessRuleViolation | InvalidArgumentException $error) {
    echo 'Refuse : ', $error->getMessage(), PHP_EOL;
    $status = 1;
} catch (Throwable $error) {
    $incident = bin2hex(random_bytes(4));
    error_log(sprintf('incident %s : %s : %s', $incident, $error::class, $error->getMessage()));
    echo "Erreur technique. Reference : {$incident}", PHP_EOL;
    $status = 1;
}

echo 'Etat actuel : ', json_encode($items->findById($itemId)), PHP_EOL;
exit($status);
