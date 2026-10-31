<?php

namespace App\Billing\Support;

use Illuminate\Database\Connection;
use PDO;
use Throwable;

/**
 * A long-lived queue worker must never carry a half-open transaction into its next job. A failed COMMIT
 * (SQLite "database is locked") can leave the PDO transaction open while Laravel's counter is already back at
 * zero, and every later BEGIN then fails with "cannot start a transaction within a transaction".
 */
final class TransactionGuard
{
    /** @param  bool  $force  also roll back transactions Laravel still counts (only safe between jobs) */
    public static function reset(bool $force = false): void
    {
        $manager = app('db');

        foreach ($manager->getConnections() as $name => $connection) {
            try {
                self::resetConnection($connection, $force);
            } catch (Throwable) {
                $manager->purge($name);
            }
        }
    }

    private static function resetConnection(Connection $connection, bool $force): void
    {
        if ($force && $connection->transactionLevel() > 0) {
            $connection->rollBack(0);
        }

        $pdo = $connection->getRawPdo();

        if ($connection->transactionLevel() === 0 && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
