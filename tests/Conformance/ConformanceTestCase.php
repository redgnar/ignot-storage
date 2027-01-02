<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Tests\MigratesDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

abstract class ConformanceTestCase extends KernelTestCase
{
    use MigratesDatabase;

    private static bool $migrated = false;

    protected Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        if (!self::$migrated) {
            $this->startOver();
            self::$migrated = true;
        }
    }

    protected function tearDown(): void
    {
        $this->emptyTheSystemTables();
        $this->connection->close();
        parent::tearDown();
    }

    protected function emptyTheSystemTables(): void
    {
        foreach (['list_shapes', 'list_counts', 'command_runs', 'store_mark', 'access_tokens', 'profiles', 'migration_jobs', 'type_references', 'type_versions', 'types'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
    }

    /** A run that was interrupted leaves its tables behind. */
    private function startOver(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $drops = $this->connection->createSchemaManager()->introspectSchema()->toDropSql($platform);

        $checks = match (true) {
            $platform instanceof AbstractMySQLPlatform => 'SET FOREIGN_KEY_CHECKS = %d',
            $platform instanceof SQLitePlatform => 'PRAGMA foreign_keys = %d',
            default => null,
        };

        if ($checks !== null) {
            $drops = [\sprintf($checks, 0), ...$drops, \sprintf($checks, 1)];
        }

        foreach ($drops as $drop) {
            $this->connection->executeStatement($drop);
        }

        self::migrate();
    }
}
