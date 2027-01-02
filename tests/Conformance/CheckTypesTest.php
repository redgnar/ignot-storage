<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Migrations\MigrationState;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

/** That it finds nothing after any other test is held by ObjectsConformanceTestCase. */
final class CheckTypesTest extends ObjectsConformanceTestCase
{
    private const array UNIT = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => 'cascade', 'required' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->define('unit', [['name' => 'title', 'kind' => 'text', 'max_length' => 80, 'filterable' => true]]);
        $this->define('contract', [
            ['name' => 'title', 'kind' => 'text', 'max_length' => 80, 'filterable' => true],
            ['name' => 'note', 'kind' => 'text', 'required' => true],
            ['name' => 'price', 'kind' => 'decimal', 'precision' => 10, 'scale' => 2, 'filterable' => true],
            self::UNIT,
            ['name' => 'place', 'kind' => 'structure', 'fields' => [['name' => 'town', 'kind' => 'text', 'max_length' => 50, 'searchable' => true]]],
        ], lookups: [['equal' => ['title'], 'sort' => 'price']], versioned: true);
        $this->write($this->connection, 'unit', 1, '{"title":"a"}');
        $this->write($this->connection, 'contract', 1, \sprintf('{"title":"a","note":"b","price":1.5,"unit":"%s"}', self::id(1)));
    }

    /** @param list<string> $expected */
    #[TestWith(['DROP TABLE data_contract_v1_place', ['Missing table data_contract_v1_place']])]
    #[TestWith(['DROP TABLE data_contract_revisions', ['Missing table data_contract_revisions']])]
    #[TestWith(['CREATE TABLE data_contract_v1_gone (id INTEGER)', ['Left table data_contract_v1_gone']])]
    #[TestWith(['CREATE TABLE data_contract_v2 (id INTEGER)', ['Left table data_contract_v2']])]
    #[TestWith(['CREATE TABLE data_contract_rejected (id INTEGER)', ['Left table data_contract_rejected']])]
    #[TestWith(['CREATE TABLE data_gone_objects (id INTEGER)', ['Left table data_gone_objects']])]
    #[TestWith(['ALTER TABLE data_contract_v1 DROP COLUMN note', ['Missing column data_contract_v1.note']])]
    #[TestWith(['ALTER TABLE data_contract_v1 RENAME COLUMN note TO notes', ['Missing column data_contract_v1.note', 'Left column data_contract_v1.notes']])]
    #[TestWith(['ALTER TABLE data_contract_v1 ADD COLUMN gone INTEGER', ['Left column data_contract_v1.gone']])]
    #[TestWith(['ALTER TABLE data_contract_v1_place DROP COLUMN _folded_town', ['Missing column data_contract_v1_place._folded_town']])]
    #[TestWith(['ALTER TABLE data_contract_objects ADD COLUMN owner_v2_id INTEGER', ['Left column data_contract_objects.owner_v2_id']])]
    #[TestWith(['CREATE INDEX ix9_data_contract_v1 ON data_contract_v1 (price)', ['Left index ix9_data_contract_v1 of data_contract_v1 (price)']])]
    #[TestWith(['CREATE INDEX of_somebody_else ON data_contract_v1 (price)', []])]
    #[TestWith(['CREATE TABLE data_warehouse (id INTEGER)', []])]
    public function testWhatIsDifferentIsNamed(string $sql, array $expected): void
    {
        // WHEN
        $this->connection->executeStatement($sql);

        // THEN
        self::assertSame($expected, $this->differences());
        $this->undo();
    }

    public function testAnIndexThatIsMissingIsNamed(): void
    {
        // WHEN
        $this->connection->executeStatement('DROP INDEX ix1_data_contract_v1' . ($this->isMariaDb() ? ' ON data_contract_v1' : ''));

        // THEN
        self::assertSame(['Missing index of data_contract_v1 (title,id)'], $this->differences());
        $this->undo();
    }

    /** SQLite can change neither. */
    public function testAColumnThatRefusesValuesIsNamedAndOneThatTakesMoreIsNot(): void
    {
        foreach ([
            ['title', 'VARCHAR(100)', 'NULL', []],
            ['title', 'VARCHAR(70)', 'NULL', ['Different column data_contract_v1.title']],
            ['title', 'VARCHAR(80)', 'NOT NULL', ['Different column data_contract_v1.title']],
            ['title', 'VARCHAR(80)', 'NULL', []],
            ['note', 'VARCHAR(100)', 'NOT NULL', ['Different column data_contract_v1.note']],
            ['note', $this->isMariaDb() ? 'LONGTEXT' : 'TEXT', 'NULL', []],
            ['price', 'NUMERIC(12, 2)', 'NULL', ['Different column data_contract_v1.price']],
            ['price', 'NUMERIC(10, 2)', 'NULL', []],
        ] as [$column, $type, $null, $expected]) {
            if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
                break;
            }

            // WHEN
            $this->connection->executeStatement($this->isMariaDb()
                ? \sprintf('ALTER TABLE data_contract_v1 MODIFY %s %s %s', $column, $type, $null)
                : \sprintf('ALTER TABLE data_contract_v1 ALTER %1$s TYPE %2$s, ALTER %1$s %3$s NOT NULL', $column, $type . ($column === 'price' ? '' : ' COLLATE "C"'), $null === 'NULL' ? 'DROP' : 'SET'));

            // THEN
            self::assertSame($expected, $this->differences(), $column . ' ' . $type . ' ' . $null);
        }

        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // WHEN
            $this->connection->executeStatement('ALTER TABLE data_contract_v1 ALTER note TYPE TEXT COLLATE "default"');

            // THEN
            self::assertSame(['Different column data_contract_v1.note'], $this->differences());
            $this->connection->executeStatement('ALTER TABLE data_contract_v1 ALTER note TYPE TEXT COLLATE "C"');
        }

        // WHEN
        $this->connection->executeStatement('ALTER TABLE data_contract_revisions ADD COLUMN gone INTEGER');

        // THEN
        self::assertSame(['Left column data_contract_revisions.gone'], $this->differences());
        $this->undo();
    }

    public function testAForeignKeyThatIsMissingOrNotCheckedIsNamed(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $key = 'foreign key of data_contract_v1 (id) to data_contract_objects';
        self::assertSame([], $this->differences());

        if (!$platform instanceof SQLitePlatform) {
            // WHEN
            $this->connection->executeStatement(\sprintf('ALTER TABLE data_contract_v1 DROP %s fk_data_contract_v1', $this->isMariaDb() ? 'FOREIGN KEY' : 'CONSTRAINT'));

            // THEN
            self::assertSame(['Missing ' . $key], $this->differences());
        }

        if ($platform instanceof PostgreSQLPlatform) {
            // WHEN
            $this->connection->executeStatement('ALTER TABLE data_contract_v1 ADD CONSTRAINT fk_data_contract_v1 FOREIGN KEY (id) REFERENCES data_contract_objects (id) NOT VALID');

            // THEN
            self::assertSame(['Unfinished foreign key fk_data_contract_v1 of data_contract_v1'], $this->differences());
        }

        $this->undo();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNothingIsNamedAtAnyMomentOfAMigration(bool $passes): void
    {
        // GIVEN
        $migrator = new Migrator($this->connection);
        $fields = array_map(self::described(...), [['name' => 'note', 'kind' => $passes ? 'text' : 'integer', 'required' => true], self::UNIT, ['name' => 'scan', 'kind' => 'file']]);
        $id = $migrator->start(['name' => 'contract', 'description' => 'A type.', 'fields' => $fields, 'versioned' => true], [
            ['remove' => ['field' => 'title']], ['remove' => ['field' => 'price']], ['remove' => ['field' => 'place']], ...$passes ? [] : [['cast' => ['field' => 'note']]],
        ]);
        self::assertSame([], $this->differences());
        self::assertSame([], $this->blocked());

        // WHEN
        foreach ($migrator->steps() as $progress) {
            // THEN
            self::assertNull($progress->failure);
            self::assertSame([], $this->differences(), $progress->migration->state->value);
        }

        self::assertSame($passes ? MigrationState::Switched : MigrationState::Blocked, $migrator->find('contract', $id)->state);
        self::assertSame($passes ? [] : ['contract ' . $id->value], $this->blocked());

        // WHEN
        $passes ? new Migrator($this->connection, new MockClock('2027-02-01'))->run() : $migrator->abandon('contract', $id);

        // THEN
        self::assertFalse($migrator->find('contract', $id)->hasTables);
        self::assertSame([], $this->differences());
        self::assertSame([], $this->blocked());

        // WHEN
        $this->connection->executeStatement('CREATE TABLE data_contract_v' . ($passes ? 1 : 2) . ' (id INTEGER)');

        // THEN
        self::assertSame(['Left table data_contract_v' . ($passes ? 1 : 2)], $this->differences());
        $this->undo();
    }

    private function undo(): void
    {
        foreach (['data_gone_objects', 'data_warehouse'] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }

        $this->differences = $this->differences();
    }

    private function isMariaDb(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
