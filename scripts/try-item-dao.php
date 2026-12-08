<?php

declare(strict_types=1);

use PretMateriel\Dao\ItemDao;

// scripts/try-item-dao.php : essai manuel du DAO items (support de l'etape 1).

require __DIR__ . '/../vendor/autoload.php';

/** @var PDO $pdo */
$pdo = require __DIR__ . '/../config/database.php';
$items = new ItemDao($pdo);

echo 'findById(1)   : ', json_encode($items->findById(1)), PHP_EOL;
echo 'findById(999) : ', json_encode($items->findById(999)), PHP_EOL;
echo 'findAll()     : ', count($items->findAll()), ' materiels', PHP_EOL;
