<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Domain\Types\Field\Fields;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalTypeTables;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Index;
use PHPUnit\Framework\Attributes\DataProvider;

final class TypeTablesTest extends ConformanceTestCase
{
    private DbalTypeTables $tables;

    /** @var list<array{TypeName, MajorVersion}> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tables = new DbalTypeTables($this->connection);
    }

    protected function tearDown(): void
    {
        foreach ($this->created as [$type, $major]) {
            $this->tables->drop($type, $major);
        }

        parent::tearDown();
    }

    public function testItKeepsAValueOfEveryKind(): void
    {
        // GIVEN
        $this->create(self::definition('order', [
            ['name' => 'text', 'kind' => 'text'],
            ['name' => 'short', 'kind' => 'text', 'max_length' => 5, 'filterable' => true],
            ['name' => 'integer', 'kind' => 'integer'],
            ['name' => 'decimal', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2],
            ['name' => 'date', 'kind' => 'date'],
            ['name' => 'moment', 'kind' => 'datetime'],
            ['name' => 'boolean', 'kind' => 'boolean'],
            ['name' => 'choice', 'kind' => 'choice', 'options' => ['a']],
            ['name' => 'address', 'kind' => 'external_address'],
            ['name' => 'scan', 'kind' => 'file'],
        ]));
        $values = [
            'text' => str_repeat('😀', 20_000),
            'short' => 'żółć ',
            'integer' => \PHP_INT_MIN,
            'decimal' => '-9999999999999.99',
            'date' => '2026-02-28',
            'moment' => '2026-12-28 23:59:59',
            'boolean' => 1,
            'choice' => 'a',
            'address' => 'https://example.com/?q=ą',
            'scan' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b77',
        ];

        // WHEN
        $this->insert('data_order_v1', ['id' => $this->plantObject(1)] + $values);

        // THEN
        $row = $this->connection->fetchAssociative('SELECT * FROM data_order_v1');
        self::assertIsArray($row);
        $decimal = $row['decimal'];
        self::assertSame($values['decimal'], \is_float($decimal) ? var_export($decimal, true) : $decimal);
        unset($row['id'], $row['decimal'], $values['decimal']);
        self::assertEquals($values, $row);
    }

    #[DataProvider('columnsOfText')]
    public function testTextIsComparedAndOrderedExactly(bool $filterable): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'word', 'kind' => 'text', 'max_length' => 20, 'filterable' => $filterable]]));

        foreach (['ąbc', 'abc ', 'abc', 'Abc', '😀', "\u{FFFD}"] as $number => $word) {
            $this->insert('data_order_v1', ['id' => $this->plantObject($number), 'word' => $word]);
        }

        // The locale of the PostgreSQL image orders like bytes too, so the order alone would not show a missing collation.
        $collation = $this->connection->createSchemaManager()->introspectTable('data_order_v1')->getColumn('word')->getPlatformOptions()['collation'] ?? null;
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'C' : $collation, $collation);

        // WHEN
        $equal = $this->connection->fetchFirstColumn("SELECT word FROM data_order_v1 WHERE word = 'abc'");
        $ordered = $this->connection->fetchFirstColumn('SELECT word FROM data_order_v1 ORDER BY word');

        // THEN
        self::assertSame(['abc'], $equal);
        self::assertSame(['Abc', 'abc', 'abc ', 'ąbc', "\u{FFFD}", '😀'], $ordered);
    }

    /** @return iterable<string, array{bool}> */
    public static function columnsOfText(): iterable
    {
        yield 'indexed' => [true];
        yield 'not indexed' => [false];
    }

    public function testARequiredFieldNeedsAValueAndAnotherDoesNot(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'must', 'kind' => 'integer', 'required' => true], ['name' => 'may', 'kind' => 'integer']]));
        $this->insert('data_order_v1', ['id' => $this->plantObject(1), 'must' => 1]);

        // THEN
        $this->expectException(NotNullConstraintViolationException::class);

        // WHEN
        $this->insert('data_order_v1', ['id' => $this->plantObject(2), 'must' => null]);
    }

    public function testARowNeedsItsObject(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'a', 'kind' => 'integer']]));

        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->insert('data_order_v1', ['id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99']);
    }

    public function testARevisionNeedsItsObject(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'a', 'kind' => 'integer']], versioned: true));

        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->insert('data_order_revisions', ['object_id' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b99', 'rev' => 1, 'type_major' => 1, 'type_minor' => 0, 'content' => '{}', 'created_at' => '2026-12-28 12:00:00', 'created_by' => 'somebody']);
    }

    public function testOnlyKeysAndFilterableFieldsAreIndexed(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'a', 'kind' => 'integer', 'filterable' => true], ['name' => 'b', 'kind' => 'integer']], versioned: true));

        // WHEN
        $manager = $this->connection->createSchemaManager();
        $data = $manager->introspectTable('data_order_v1')->getIndexes();
        $changes = $manager->introspectTable('data_order_changes')->getIndexes();

        // THEN
        self::assertSame(['a', 'id'], $data['ix1_data_order_v1']->getColumns());
        self::assertCount(2, $data);
        self::assertSame(['object_id', 'seq'], $changes['ix1_data_order_changes']->getColumns());
        // introspectTable() answers with the index DBAL would add, whether or not it is there. This leaves out the primary key.
        self::assertCount(1, $manager->introspectTableIndexesByUnquotedName('data_order_changes'));
        self::assertCount(0, $manager->introspectTableIndexesByUnquotedName('data_order_revisions'));
    }

    public function testALookupHasAnIndexOfItsFieldsInTheirOrder(): void
    {
        // GIVEN
        $fields = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true], ['a', 'group', 'c']);
        $this->create(self::definition('order', $fields, lookups: [['equal' => ['group', 'a'], 'sort' => 'c'], ['equal' => ['c', 'a']]]));

        // WHEN
        $indexes = $this->connection->createSchemaManager()->introspectTable('data_order_v1')->getIndexes();

        // THEN
        $columns = array_values(array_map(static fn(Index $index): array => $index->getUnquotedColumns(), array_filter($indexes, static fn(Index $index): bool => str_starts_with($index->getName(), 'lk'))));
        self::assertEqualsCanonicalizing([['group', 'a', 'c', 'id'], ['c', 'a', 'id']], $columns);
        self::assertCount(6, $indexes);
    }

    public function testTheLongestKeyOfALookupFits(): void
    {
        // GIVEN
        $fields = [
            ...array_map(static fn(int $length): array => ['name' => 'f' . $length, 'kind' => 'text', 'max_length' => $length, 'filterable' => true], [255, 254, 141]),
            ['name' => 'n', 'kind' => 'decimal', 'precision' => 15, 'scale' => 7, 'filterable' => true],
        ];
        $this->create(self::definition('order', $fields, lookups: [['equal' => ['f255', 'f254', 'f141'], 'sort' => 'n']]));

        // PostgreSQL compresses a text that repeats itself, and then looks at its size.
        $text = static fn(int $length): string => implode('', array_map(static fn(int $place): string => mb_chr(0x20000 + ($place * $place * 31 + $place * 7919) % 42000), range($length, 2 * $length - 1)));

        // WHEN
        $this->insert('data_order_v1', ['id' => $this->plantObject(1), 'n' => '12345678.1234567'] + array_combine(['f255', 'f254', 'f141'], array_map($text, [255, 254, 141])));

        // THEN
        self::assertSame(1, (int) $this->connection->executeStatement("UPDATE data_order_v1 SET n = 2 WHERE f141 <> ''"));
    }

    public function testFilesAreFoundByTheirObjectAndByTheirState(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'scan', 'kind' => 'file']]));

        // WHEN
        $indexes = $this->connection->createSchemaManager()->introspectTable('data_order_files')->getIndexes();

        // THEN
        self::assertSame([['object_id', 'id'], ['state', 'id']], [$indexes['ix1_data_order_files']->getColumns(), $indexes['ix2_data_order_files']->getColumns()]);
    }

    public function testNamesMayBeWordsOfSqlAndAsLongAsAllowed(): void
    {
        // GIVEN
        $long = str_repeat('a', 23);
        $fields = array_map(
            static fn(string $name): array => ['name' => $name, 'kind' => 'integer', 'filterable' => true],
            ['select', 'group', 'order', 'user', 'rowid', $long . 'x', $long . 'y'],
        );
        $structures = array_map(static fn(string $name): array => ['name' => $name, 'kind' => 'structure', 'fields' => self::fields($fields)], ['table', $long . 'a', $long . 'b']);

        // WHEN
        $this->create(self::definition(str_repeat('t', 24), [...$fields, ...$structures]), 99);

        // THEN
        $table = $this->connection->createSchemaManager()->introspectTable('data_' . str_repeat('t', 24) . '_v99');
        self::assertCount(8, $table->getColumns());
        self::assertCount(8, $table->getIndexes());

        foreach (['table', $long . 'a', $long . 'b'] as $name) {
            self::assertCount(8, $this->connection->createSchemaManager()->introspectTable('data_' . str_repeat('t', 24) . '_v99_' . $name)->getIndexes());
        }
    }

    /** @param list<array{string, int}> $filterable a kind and a length for each */
    #[DataProvider('widest')]
    public function testARowOfTheWidestDefinitionCanBeWrittenAndChanged(array $filterable, int $others, int $length): void
    {
        // GIVEN
        $fields = $lengths = [];

        foreach ([...$filterable, ...array_fill(0, $others, ['text', null])] as $number => [$kind, $characters]) {
            $options = $kind === 'choice' ? ['options' => ['a']] : ['max_length' => $characters ?? 1000];
            $fields[] = ['name' => 'f' . $number, 'kind' => $kind, 'filterable' => $characters !== null] + $options;
            $lengths['f' . $number] = $characters ?? $length;
        }

        $places = min(8, \count($filterable));
        // Two of the long texts are as much as one lookup takes.
        $lookups = array_map(static fn(int $number): array => ['equal' => array_map(static fn(int $next): string => 'f' . ($number + $next) % $places, range(0, $places === 8 ? 3 : 1))], range(0, $places - 1));
        $lookups = array_map(static fn(array $lookup): array => \count($lookup['equal']) === 4 ? ['equal' => \array_slice($lookup['equal'], 0, 3), 'sort' => $lookup['equal'][3]] : $lookup, $lookups);
        $this->create(self::definition('order', $fields, lookups: $lookups));
        $values = static fn(string $character): array => array_map(static fn(int $length): string => str_repeat($character, $length), $lengths);
        $id = $this->plantObject(1);
        $this->insert('data_order_v1', ['id' => $id] + $values('😀'));

        // WHEN
        $changed = $this->connection->update('data_order_v1', $values('😎'), ['id' => $id]);

        // THEN
        self::assertSame(1, $changed);
    }

    #[DataProvider('searchable')]
    public function testARowWithTheMostSearchableTextsCanBeWrittenAndChanged(int $others, int $length, bool $areFilterable): void
    {
        // GIVEN
        $fields = $lengths = [];

        for ($number = 0; $number < Fields::MAX_SEARCHABLE + $others; ++$number) {
            $isSearchable = $number < Fields::MAX_SEARCHABLE;
            $fields[] = ['name' => 'f' . $number, 'kind' => 'text', 'max_length' => $isSearchable ? ($areFilterable ? 46 : 255) : 1000, 'searchable' => $isSearchable, 'filterable' => $isSearchable && $areFilterable];
            $lengths['f' . $number] = $isSearchable ? min($length, $areFilterable ? 46 : 255) : $length;
        }

        $this->create(self::definition('order', $fields));
        $values = static function (string $character) use ($lengths): array {
            $texts = array_map(static fn(int $length): string => str_repeat($character, $length), $lengths);

            foreach (\array_slice($texts, 0, Fields::MAX_SEARCHABLE) as $name => $text) {
                // As long as one can get, but for MariaDB to keep it in the row, which it does up to 40 bytes.
                $texts['_folded_' . $name] = str_repeat($text, \in_array(\strlen($text), [20, 24, 28, 32, 36, 40], true) ? intdiv(40, \strlen($text)) : 3);
            }

            return $texts;
        };
        $id = $this->plantObject(1);
        $this->insert('data_order_v1', ['id' => $id] + $values('😀'));

        // WHEN
        $changed = $this->connection->update('data_order_v1', $values('😎'), ['id' => $id]);

        // THEN
        self::assertSame(1, $changed);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function searchable(): iterable
    {
        foreach ([[68, 3], [68, 9], [68, 10], [68, 20], [68, 46], [68, 64], [68, 255], [10, 255], [0, 255]] as [$others, $length]) {
            yield \sprintf('%d others, of %d each', $others, $length) => [$others, $length, false];
            yield \sprintf('%d others, of %d each, filterable too', $others, $length) => [$others, $length, true];
        }
    }

    /** @return iterable<string, array{list<array{string, int}>, int, int}> */
    public static function widest(): iterable
    {
        $filterable = [
            'long texts' => [...array_fill(0, 5, ['text', 255]), ['text', 225]],
            'choices' => array_fill(0, 23, ['choice', 64]),
            'short texts' => array_fill(0, 32, ['text', 46]),
        ];

        foreach ($filterable as $name => $fields) {
            foreach ([[10, 175], [20, 87], [68, 26], [68, 64], [68, 120], [68, 1000]] as [$others, $length]) {
                yield \sprintf('%s and %d others of %d', $name, $others, $length) => [$fields, $others, $length];
            }
        }
    }

    public function testDroppingATypeLeavesTheOthersAlone(): void
    {
        // GIVEN
        $fields = [['name' => 'a', 'kind' => 'integer', 'filterable' => true]];
        // Named after what the databases and the store add to the names of the first one.
        $names = ['order', 'order_objects', 'order_changes', 'order_revisions', 'order_objects_pkey', 'ix1_data_order'];

        foreach ($names as $name) {
            $this->create(self::definition($name, $fields, versioned: true));
        }

        // WHEN
        $this->tables->drop(new TypeName('order'), new MajorVersion(1));
        $this->tables->drop(new TypeName('order'), new MajorVersion(1));

        // THEN
        $manager = $this->connection->createSchemaManager();
        self::assertSame([false, false, false, false], array_map(
            static fn(string $table): bool => $manager->tablesExist([$table]),
            ['data_order_v1', 'data_order_changes', 'data_order_revisions', 'data_order_objects'],
        ));

        foreach (\array_slice($names, 1) as $name) {
            self::assertTrue($manager->tablesExist(['data_' . $name . '_v1', 'data_' . $name . '_changes', 'data_' . $name . '_objects']));
        }
    }

    public function testAStructureHasATableOfItsOwn(): void
    {
        // GIVEN
        $inner = self::fields([['name' => 'must', 'kind' => 'integer', 'required' => true, 'filterable' => true], ['name' => 'may', 'kind' => 'text']]);

        // WHEN
        $this->create(self::definition('order', [
            ['name' => 'b', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'b_idx', 'kind' => 'structure', 'fields' => $inner],
            ['name' => 'other', 'kind' => 'structure', 'required' => true, 'fields' => $inner],
        ]));

        // THEN
        $manager = $this->connection->createSchemaManager();
        self::assertCount(2, $manager->introspectTable('data_order_v1')->getColumns());

        foreach (['data_order_v1_b_idx' => false, 'data_order_v1_other' => true] as $name => $required) {
            $table = $manager->introspectTable($name);
            self::assertSame([true, $required, false], array_map(static fn(string $column): bool => $table->getColumn($column)->getNotnull(), ['parent_id', 'must', 'may']));
            self::assertSame(['must', 'parent_id'], $table->getIndex('ix1_' . $name)->getColumns());
            self::assertCount(2, $table->getIndexes());
        }
    }

    public function testAListHasATableOfItsOwn(): void
    {
        // GIVEN
        $inner = self::fields([['name' => 'must', 'kind' => 'integer', 'required' => true, 'filterable' => true], ['name' => 'position', 'kind' => 'text']]);

        // WHEN
        $this->create(self::definition('order', [
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => $inner]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer', 'filterable' => true]],
        ]));

        // THEN
        $manager = $this->connection->createSchemaManager();
        self::assertCount(1, $manager->introspectTable('data_order_v1')->getColumns());

        foreach (['data_order_v1_items' => ['must' => true, 'position' => false], 'data_order_v1_tags' => ['value' => true]] as $name => $columns) {
            $table = $manager->introspectTable($name);
            $columns = ['parent_id' => true, '_position' => true] + $columns;
            self::assertSame($columns, array_map(static fn(string $column): bool => $table->getColumn($column)->getNotnull(), array_combine(array_keys($columns), array_keys($columns))));
            self::assertSame([array_keys($columns)[2], 'parent_id'], $table->getIndex('ix1_' . $name)->getColumns());
            self::assertSame(['parent_id', '_position'], $table->getPrimaryKey()?->getColumns());
            self::assertCount(1, $manager->introspectTableIndexesByUnquotedName($name));
            self::assertCount(1, $table->getForeignKeys());
        }
    }

    public function testARowOfAStructureNeedsItsObject(): void
    {
        // GIVEN
        $this->create(self::definition('order', [['name' => 'a', 'kind' => 'structure', 'fields' => self::fields([['name' => 'b', 'kind' => 'integer']])]]));
        $id = $this->plantObject(1);

        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->insert('data_order_v1_a', ['parent_id' => $id]);
    }

    public function testDroppingATypeRemovesItsStructuresWhateverTheirNames(): void
    {
        // GIVEN
        $structure = static fn(string $name): array => ['name' => $name, 'kind' => 'structure', 'fields' => self::fields([['name' => 'a', 'kind' => 'integer']])];
        $this->create(self::definition('order', [$structure('before')]));
        $this->create(self::definition('orders', [$structure('before'), ['name' => 'after', 'kind' => 'list', 'of' => ['kind' => 'text']]]));

        // WHEN
        $this->tables->drop(new TypeName('order'), new MajorVersion(1));
        $manager = $this->connection->createSchemaManager();

        // THEN
        self::assertFalse($manager->tablesExist(['data_order_v1_before']));
        self::assertTrue($manager->tablesExist(['data_orders_v1_before']));
    }

    public function testOnlyAVersionedTypeHasATableOfRevisions(): void
    {
        // WHEN
        $this->create(self::definition('order', [['name' => 'a', 'kind' => 'integer']]));
        $this->create(self::definition('customer', [['name' => 'a', 'kind' => 'integer']], versioned: true));

        // THEN
        $manager = $this->connection->createSchemaManager();
        self::assertFalse($manager->tablesExist(['data_order_revisions']));
        self::assertTrue($manager->tablesExist(['data_customer_revisions']));
    }

    /** @param array<string, mixed> $field */
    #[DataProvider('typesWithAndWithoutFiles')]
    public function testOnlyATypeWithAFileFieldHasATableOfFiles(array $field, bool $expected): void
    {
        // WHEN
        $this->create(self::definition('order', [$field]));

        // THEN
        self::assertSame($expected, $this->connection->createSchemaManager()->tablesExist(['data_order_files']));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function typesWithAndWithoutFiles(): iterable
    {
        $file = ['name' => 'scan', 'kind' => 'file', 'classification' => 'public', 'description' => 'A scan.'];
        yield 'none' => [['name' => 'a', 'kind' => 'integer'], false];
        yield 'a file' => [$file, true];
        yield 'a file in a structure' => [['name' => 'cover', 'kind' => 'structure', 'fields' => [$file]], true];
        yield 'a list of files' => [['name' => 'scans', 'kind' => 'list', 'of' => ['kind' => 'file']], true];
    }

    public function testAChangeNeedsAnObjectOfItsOwnType(): void
    {
        // GIVEN
        $fields = [['name' => 'a', 'kind' => 'integer']];
        $this->create(self::definition('customer', $fields));
        $this->create(self::definition('order', $fields));
        $id = $this->plantObject(1);
        $change = ['seq' => 1, 'object_id' => $id, 'rev' => 1, 'operation' => 'create', 'created_at' => '2026-12-28 12:00:00'];
        $this->insert('data_order_changes', $change);

        // THEN
        $this->expectException(ForeignKeyConstraintViolationException::class);

        // WHEN
        $this->insert('data_customer_changes', $change);
    }

    public function testATableIsNotReplacedByAccident(): void
    {
        // GIVEN
        $definition = self::definition('order', [['name' => 'a', 'kind' => 'integer']]);
        $this->create($definition);

        // THEN
        $this->expectException(TableExistsException::class);

        // WHEN
        $this->create($definition);
    }

    private function create(TypeDefinition $definition, int $major = 1): void
    {
        $major = new MajorVersion($major);
        $this->created[] = [$definition->name, $major];
        $this->tables->create($definition, $major);
    }

    private function plantObject(int $number): string
    {
        $id = \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
        $this->insert('data_order_objects', [
            'id' => $id,
            'rev' => 1,
            'created_at' => '2026-12-28 12:00:00',
            'created_by' => 'somebody',
            'updated_at' => '2026-12-28 12:00:00',
            'updated_by' => 'somebody',
        ]);

        return $id;
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): void
    {
        $this->connection->insert($table, array_combine(array_map($this->connection->quoteSingleIdentifier(...), array_keys($values)), $values));
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array{equal: list<string>, sort?: string}> $lookups
     */
    private static function definition(string $name, array $fields, bool $versioned = false, array $lookups = []): TypeDefinition
    {
        return new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => 'A type.', 'fields' => self::fields($fields), 'versioned' => $versioned, 'lookups' => $lookups], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(array $fields): array
    {
        return array_map(static fn(array $field): array => $field + ['classification' => 'public', 'description' => 'A field.'], $fields);
    }
}
