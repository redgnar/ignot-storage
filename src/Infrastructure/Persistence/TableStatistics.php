<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class TableStatistics
{
    public static function renew(Connection $connection, string $table): void
    {
        $name = $connection->quoteSingleIdentifier($table);
        $platform = $connection->getDatabasePlatform();

        if (!$platform instanceof AbstractMySQLPlatform) {
            // An index that is being built waits for every query, also for one that waits for the index.
            $connection->executeStatement(($platform instanceof PostgreSQLPlatform ? 'ANALYZE (SKIP_LOCKED) ' : 'ANALYZE ') . $name);

            return;
        }

        // MariaDB does not fail, it answers with a row that says so.
        foreach ($connection->fetchAllAssociative('ANALYZE TABLE ' . $name) as $row) {
            if (\is_string($row['Msg_type']) && strtolower($row['Msg_type']) === 'error') {
                throw new \RuntimeException(\sprintf('The statistics of "%s" were not renewed: %s', $table, \is_string($row['Msg_text']) ? $row['Msg_text'] : ''));
            }
        }
    }
}
