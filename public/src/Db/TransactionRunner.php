<?php

declare(strict_types=1);

namespace PretMateriel\Db;

use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use Throwable;

/**
 * Frontiere transactionnelle : execute une operation dans UNE transaction.
 *
 * - Valide (commit) si l'operation se termine sans exception.
 * - Annule (rollBack) puis propage l'exception dans tous les autres cas.
 * - Refuse d'etre appelee dans une transaction deja ouverte : MariaDB ne
 *   gere pas l'imbrication de transactions comme on pourrait l'imaginer.
 * Toutes les ecritures de l'operation doivent passer par LA MEME connexion PDO.
 *
 * v5 : runWithRetry rejoue l'unite complete quand le moteur l'a annulee pour une
 * raison temporaire (interblocage, ligne modifiee depuis l'instantane).
 */
final class TransactionRunner
{
    /**
     * Codes MariaDB d'une transaction annulee que l'on peut rejouer :
     * 1213 = interblocage (la victime est annulee en entier),
     * 1020 = ligne modifiee depuis l'instantane (protection par instantane).
     * 1205 (attente trop longue) n'y figure pas volontairement.
     */
    private const RETRYABLE_CODES = [1213, 1020];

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

    /**
     * Comme run(), avec au plus $maxAttempts essais. Chaque essai rejoue l'operation
     * COMPLETE dans une nouvelle transaction. Seules les erreurs 1213 et 1020 sont
     * rejouees ; toute autre exception (refus metier, 1205, panne) est propagee tout
     * de suite. Apres le dernier essai, l'erreur est propagee.
     *
     * L'operation ne doit avoir aucun effet hors base (courriel, fichier, appel
     * reseau) : elle peut etre executee plusieurs fois.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function runWithRetry(callable $operation, int $maxAttempts = 3): mixed
    {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Le nombre d\'essais doit etre au moins 1.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->run($operation);
            } catch (Throwable $error) {
                if ($attempt >= $maxAttempts || !self::isRetryable($error)) {
                    throw $error;
                }
            }
        }
    }

    private static function isRetryable(Throwable $error): bool
    {
        return $error instanceof PDOException
            && in_array((int) ($error->errorInfo[1] ?? 0), self::RETRYABLE_CODES, true);
    }
}
