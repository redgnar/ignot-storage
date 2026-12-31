<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Infrastructure\Persistence\DbalTypeTables;
use App\Infrastructure\Persistence\TableStatistics;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class TypeStatisticsTest extends ObjectsConformanceTestCase
{
    public function testEveryTableOfTheTypeIsCountedAndNoOther(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        // GIVEN
        $fields = [['name' => 'number', 'kind' => 'text', 'max_length' => 20, 'filterable' => true], ['name' => 'scan', 'kind' => 'file'], ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20, 'filterable' => true]]];
        $type = $this->define('sale', $fields, versioned: true);
        $this->define('sale_line', $fields, versioned: true);

        foreach (['sale', 'sale_line'] as $name) {
            $this->write($this->connection, $name, 1, '{"number": "A-1", "tags": ["one"]}');
        }

        // WHEN
        new DbalTypeTables($this->connection)->renew($type);

        // THEN
        $counted = $this->connection->fetchFirstColumn(match (true) {
            $platform instanceof PostgreSQLPlatform => "SELECT relname FROM pg_class WHERE relkind = 'r' AND relname LIKE 'data_sale_%' AND reltuples > 0 ORDER BY 1",
            // It also counts by itself, so the tables of the other type say nothing.
            $platform instanceof AbstractMySQLPlatform => "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'data_sale_%' AND table_name NOT LIKE 'data_sale_line_%' AND table_rows > 0 ORDER BY 1",
            default => "SELECT DISTINCT tbl FROM sqlite_stat1 WHERE tbl LIKE 'data_sale_%' ORDER BY 1",
        });
        self::assertSame(['data_sale_changes', 'data_sale_objects', 'data_sale_revisions', 'data_sale_v1', 'data_sale_v1_tags'], $counted);
    }

    public function testATableSomebodyIsWorkingOnIsNotWaitedFor(): void
    {
        // GIVEN
        $type = $this->define('sale', [['name' => 'number', 'kind' => 'text', 'max_length' => 20, 'filterable' => true]]);
        $this->write($this->connection, 'sale', 1, '{"number": "A-1"}');
        $other = $this->otherConnection();

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $other->beginTransaction();
            $other->executeStatement('LOCK TABLE data_sale_v1 IN SHARE UPDATE EXCLUSIVE MODE');
            $this->connection->executeStatement("SET lock_timeout = '1s'");
        }

        // WHEN
        new DbalTypeTables($this->connection)->renew($type);
        $other->close();

        // THEN
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM data_sale_v1'));
    }

    public function testStatisticsThatAreNotRenewedAreAFailure(): void
    {
        // THEN
        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/data_nothing/');

        // WHEN
        TableStatistics::renew($this->connection, 'data_nothing');
    }
}
