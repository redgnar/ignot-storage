<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

final class TableStatistics
{
    public static function renew(Connection $connection, string $table): void
    {
        $name = $connection->quoteSingleIdentifier($table);

        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('ANALYZE ' . $name);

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
