<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use PDO;
use Throwable;

/**
 * Classifies failures that end a database transaction rather than one
 * statement (#1231 review): a deadlock or lock wait (which InnoDB may roll
 * back entirely) and a lost connection.
 *
 * @internal
 */
final class TransactionFailure
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    public static function endsTransaction(Throwable $throwable): bool
    {
        $detector = new self();

        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            if ($detector->causedByConcurrencyError($current) || $detector->causedByLostConnection($current)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this failure ended the connection's open transaction, so nothing
     * more can be written in it: MySQL/MariaDB rolled it back for a deadlock,
     * PostgreSQL aborted it, or the connection is gone. A failure restored from
     * history has the same class and message as a live one, but leaves the
     * transaction open, so only the transaction's state tells them apart.
     */
    public static function endedOpenTransaction(Throwable $throwable, Connection $connection): bool
    {
        if (! self::endsTransaction($throwable) || $connection->transactionLevel() === 0) {
            return false;
        }

        $pdo = $connection->getRawPdo();
        if (! $pdo instanceof PDO) {
            return true;
        }

        try {
            // MySQL reports a deadlock in an error packet, which carries no status
            // flags, so PDO still says "in transaction" until the next statement
            // succeeds. An aborted PostgreSQL transaction refuses the statement.
            $pdo->query('SELECT 1');

            return ! $pdo->inTransaction();
        } catch (Throwable) {
            return true;
        }
    }
}
