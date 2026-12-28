<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class SystemTablesTest extends ConformanceTestCase
{
    public function testTheChangeCounterStartsAtZero(): void
    {
        // WHEN
        $rows = $this->connection->fetchFirstColumn('SELECT last_seq FROM change_counter');

        // THEN
        self::assertEquals([0], $rows);
    }

    public function testATypeNameIsTakenOnce(): void
    {
        // THEN
        $this->expectException(UniqueConstraintViolationException::class);

        // WHEN
        $this->connection->insert('types', ['id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12', 'name' => 'conformance', 'description' => '', 'created_at' => '2026-12-28 12:00:00']);
    }

    public function testAnObjectNeedsItsType(): void
    {
        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->connection->insert('objects', ['id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b13', 'type_id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12', 'rev' => 1, 'created_at' => '2026-12-28 12:00:00']);
    }
}
