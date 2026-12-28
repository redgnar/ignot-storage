<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

abstract class ConformanceTestCase extends KernelTestCase
{
    protected const string TYPE_ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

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

        $this->connection->insert('types', ['id' => self::TYPE_ID, 'name' => 'conformance', 'description' => 'A type.', 'created_at' => '2026-12-28 12:00:00']);
    }

    protected function tearDown(): void
    {
        foreach (['change_log', 'objects', 'type_versions', 'types'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }

        $this->connection->close();
        parent::tearDown();
    }

    protected function plantObject(int $number): string
    {
        $id = \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
        $this->connection->insert('objects', ['id' => $id, 'type_id' => self::TYPE_ID, 'rev' => 1, 'created_at' => '2026-12-28 12:00:00']);

        return $id;
    }

    /** A run that was interrupted leaves its tables behind. */
    private function startOver(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $drops = $this->connection->createSchemaManager()->introspectSchema()->toDropSql($platform);

        if ($platform instanceof AbstractMySQLPlatform) {
            array_unshift($drops, 'SET FOREIGN_KEY_CHECKS = 0');
            $drops[] = 'SET FOREIGN_KEY_CHECKS = 1';
        }

        foreach ($drops as $drop) {
            $this->connection->executeStatement($drop);
        }

        self::assertNotNull(self::$kernel);
        $console = new Application(self::$kernel);
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $status = $console->run(new ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]), $output);
        self::assertSame(0, $status, $output->fetch());
    }
}
