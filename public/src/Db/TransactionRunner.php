<?php

declare(strict_types=1);

namespace PretMateriel\Db;

use LogicException;
use PDO;
use Throwable;

/**
 * Frontiere transactionnelle : execute une operation dans UNE transaction.
 *
 * - Valide (commit) si l'operation se termine sans exception.
 * - Annule (rollBack) puis propage l'exception dans tous les autres cas.
 * - Refuse d'etre appelee dans une transaction deja ouverte : MariaDB ne
 *   gere pas l'imbrication de transactions comme on pourrait l'imaginer.
 * Toutes les ecritures de l'operation doivent passer par LA MEME connexion PDO.
 */
final class TransactionRunner
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Transaction deja ouverte : imbrication non prise en charge.');
        }

        $this->pdo->beginTransaction();

        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $error;
        }
    }
}
