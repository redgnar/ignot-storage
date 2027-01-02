<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Objects\StoreMark;
use App\Infrastructure\Persistence\DbalStoreMarks;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

final class SystemTablesTest extends ConformanceTestCase
{
    public function testTheChangesOfATypeAreCountedFromZero(): void
    {
        // WHEN
        $this->plantType('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11');

        // THEN
        self::assertEquals([0], $this->connection->fetchFirstColumn('SELECT last_change FROM types'));
    }

    public function testATypeNameIsTakenOnce(): void
    {
        // GIVEN
        $this->plantType('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11');

        // THEN
        $this->expectException(UniqueConstraintViolationException::class);

        // WHEN
        $this->plantType('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12');
    }

    public function testAVersionNeedsItsType(): void
    {
        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->connection->insert('type_versions', ['type_id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b12', 'major' => 1, 'minor' => 0, 'definition' => '{}', 'state' => 'active', 'created_at' => '2026-12-28 12:00:00']);
    }

    public function testAStoreHasOneMarkOrNone(): void
    {
        // GIVEN
        $marks = new DbalStoreMarks($this->connection);
        $none = $marks->current();

        // WHEN
        $marks->put(new StoreMark('0123abcd'));
        $marks->put(new StoreMark('0123abce'));

        // THEN
        self::assertNull($none);
        self::assertSame('0123abce', $marks->current()?->value);
        self::assertEquals([1], $this->connection->fetchFirstColumn('SELECT COUNT(*) FROM store_mark'));
    }

    public function testAMigrationReadsTheSchemaWhateverTheDatabaseCounted(): void
    {
        // GIVEN
        $this->connection->executeQuery($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? 'ANALYZE TABLE types' : 'ANALYZE types')->free();

        // WHEN
        $schema = $this->connection->createSchemaManager()->introspectSchema();

        // THEN
        self::assertTrue($schema->hasTable('types'));
        self::assertFalse($schema->hasTable('sqlite_stat1'));
    }

    private function plantType(string $id): void
    {
        $this->connection->insert('types', ['id' => $id, 'name' => 'conformance', 'description' => 'A type.', 'created_at' => '2026-12-28 12:00:00']);
    }
}
