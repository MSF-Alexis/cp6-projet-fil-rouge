<?php

declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

use PretMateriel\Dao\ItemDao;
use PretMateriel\Dao\LoanDao;
use PretMateriel\Db\TransactionRunner;
use PretMateriel\Service\LoanService;

// scripts/observe-isolation.php : etape 4, ce que voient les connexions.
// Deux connexions dans UN processus, dans un ordre controle (aucune pause) :
//   A ouvre une transaction et lit le stock, B emprunte et valide, A relit.
// Usage : php scripts/observe-isolation.php RR|RC [--sans-snapshot]
//   RR = REPEATABLE READ, RC = READ COMMITTED.
//   --sans-snapshot desactive innodb_snapshot_isolation pour la session de A.
// Travaille sur la base de developpement (materiel 5). Le stock est restaure a la fin ;
// l'emprunt de nettoyage reste dans la table loans (02_seed.sql remet tout a zero).
// La lecture verrouillante n'apparait qu'une fois ItemDao::findByIdForUpdate ecrite.

const ITEM_ID = 5;
const BOB_ID = 2;

if (PHP_SAPI !== 'cli') {
    exit('Ce script se lance en ligne de commande.' . PHP_EOL);
}

$levels = ['RR' => 'REPEATABLE READ', 'RC' => 'READ COMMITTED'];
$arguments = array_slice($argv, 1);
$withoutSnapshot = in_array('--sans-snapshot', $arguments, true);
$arguments = array_values(array_filter($arguments, static fn (string $a): bool => $a !== '--sans-snapshot'));

if (count($arguments) !== 1 || !isset($levels[strtoupper($arguments[0])])) {
    fwrite(STDERR, 'Usage : php scripts/observe-isolation.php RR|RC [--sans-snapshot]' . PHP_EOL);
    exit(2);
}

$level = $levels[strtoupper($arguments[0])];

/** @var PDO $pdoA */
$pdoA = require __DIR__ . '/../config/database.php';
/** @var PDO $pdoB */
$pdoB = require __DIR__ . '/../config/database.php';

$itemsA = new ItemDao($pdoA);
$itemsB = new ItemDao($pdoB);
$serviceB = new LoanService($itemsB, new LoanDao($pdoB), new TransactionRunner($pdoB));

$start = $itemsB->findById(ITEM_ID);
if ($start === null || $start['available_quantity'] < 1) {
    fwrite(STDERR, 'Le materiel 5 doit etre disponible : reinitialisez la base (02_seed.sql).' . PHP_EOL);
    exit(2);
}

$pdoA->exec("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
if ($withoutSnapshot) {
    $pdoA->exec('SET SESSION innodb_snapshot_isolation = OFF');
}

$settings = $pdoA->query('SELECT @@transaction_isolation AS isolation, @@innodb_snapshot_isolation AS snapshot')->fetch();
echo 'Connexion A : niveau ', $settings['isolation'],
    ' ; innodb_snapshot_isolation = ', (int) $settings['snapshot'] === 1 ? 'ON' : 'OFF', PHP_EOL, PHP_EOL;

$step = 0;
$show = static function (string $who, string $action, string $result) use (&$step): void {
    $step++;
    echo str_pad((string) $step, 7), str_pad($who, 6), str_pad($action, 50), $result, PHP_EOL;
};

echo str_pad('etape', 7), str_pad('qui', 6), str_pad('action (materiel 5)', 50), 'resultat', PHP_EOL;

$loanId = null;

try {
    $pdoA->beginTransaction();
    $show('A', 'ouvre une transaction', 'ok');

    $first = $itemsA->findById(ITEM_ID);
    $show('A', 'lecture ordinaire du stock', (string) $first['available_quantity']);

    $loanId = $serviceB->borrow(BOB_ID, ITEM_ID);
    $show('B', 'emprunte un exemplaire et valide', 'emprunt ' . $loanId);

    $second = $itemsA->findById(ITEM_ID);
    $show('A', 'lecture ordinaire du stock (2e fois)', (string) $second['available_quantity']);

    if (!method_exists($itemsA, 'findByIdForUpdate')) {
        $show('A', 'lecture verrouillante (FOR UPDATE)', 'methode a ecrire (chapitre 4)');
    } else {
        try {
            $locked = $itemsA->findByIdForUpdate(ITEM_ID);
            $show('A', 'lecture verrouillante (FOR UPDATE)', (string) $locked['available_quantity']);
        } catch (PDOException $error) {
            $show('A', 'lecture verrouillante (FOR UPDATE)', 'erreur ' . ($error->errorInfo[1] ?? '?'));
        }
    }
} finally {
    if ($pdoA->inTransaction()) {
        $pdoA->rollBack();
    }
    $show('A', 'termine sa transaction', 'ok');

    if ($loanId !== null) {
        $serviceB->giveBack(BOB_ID, $loanId);
        $show('B', 'rend l\'exemplaire (nettoyage)', 'ok');
    }
}

echo PHP_EOL, 'Stock restaure. Controle : php scripts/show-state.php', PHP_EOL;
