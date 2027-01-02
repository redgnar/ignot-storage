<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Application\Access\VisibleType;
use App\Application\Objects\ListParameters;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\PagePosition;
use App\Application\Objects\Port\ObjectReader;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\TextValue;
use App\Infrastructure\Persistence\DbalObjectReader;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Tests\Application\Access\Readers;
use App\Tests\Conformance\ObjectsConformanceTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Type as ColumnType;

/** Prints what it measured: the times depend on the machine, so only the plans are asserted. */
final class MillionObjectsTest extends ObjectsConformanceTestCase
{
    private const int OBJECTS = 1_000_000;

    /** One has a hundred thousand sales, and the others have 45 each. */
    private const int BUYERS = 20_000;

    private const array LISTS = [
        ['', 'id'],
        ['', '-total'],
        ["status == 'open'", 'id'],
        ["status == 'open'", '-total'],
        ["status == 'open' and total > 5000", 'placed_on'],
        ["status == 'lost'", 'total'],
        ["status != 'closed' and placed_on >= '2026-06-01'", '-placed_on'],
        ["total == 1234.5 or placed_on == '2026-02-02'", '-id'],
        ["id in ['0195c1a2-7b3e-7f10-9c44-100000000007', '0195c1a2-7b3e-7f10-9c44-100000009973', '0195c1a2-7b3e-7f10-9c44-100000700000']", 'id'],
        ["id in ['0195c1a2-7b3e-7f10-9c44-100000000007', '0195c1a2-7b3e-7f10-9c44-100000009973', '0195c1a2-7b3e-7f10-9c44-100000700000'] and status != 'lost'", 'placed_on'],
        ["id != '0195c1a2-7b3e-7f10-9c44-100000000007'", '-total'],
        ['', 'address.city'],
        ['', '-address.city'],
        ["address.city == 'city 00103'", 'id'],
        ["address.city == 'city 00103'", '-total'],
        ["address.city > 'city 10000' and status == 'open'", 'address.city'],
        ['address.city == null', 'id'],
        ["status == 'open'", 'address.city'],
        ["tags == 'word 00103'", 'id'],
        ["tags == 'word 00103'", '-total'],
        ["tags == 'common'", 'id'],
        ["tags == 'common'", '-total'],
        ["tags == 'other'", 'id'],
        ["tags != 'common'", 'id'],
        ["tags != 'common'", '-total'],
        ["tags == 'word 00103' or tags == 'word 00104'", 'id'],
        ["tags == 'word 00103' or status == 'lost'", 'id'],
        ["tags == 'common' and tags == 'word 00103' and status == 'open'", 'placed_on'],
        ['tags == null', 'id'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000001'", 'id'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000001'", '-total'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000007'", 'id'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000007'", 'placed_on'],
    ];

    private const array LOOKUPS = [
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000001' and status == 'closed'", 'placed_on'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000001' and status == 'closed'", '-placed_on'],
        ["buyer == '0195c1a2-7b3e-7f10-9c44-100000000001' and status == 'closed' and placed_on >= '2026-06-01' and placed_on < '2026-07-01'", 'placed_on'],
    ];

    /** The filter of a request, an order, and the filter of the profile. */
    private const array PROFILES = [
        ['', 'id', "buyer == '0195c1a2-7b3e-7f10-9c44-100000000007'"],
        ['total > 100', '-total', "status == 'open'"],
        ['', '-total', "id == '0195c1a2-7b3e-7f10-9c44-100000000007'"],
        ['', 'placed_on', "tags == 'word 00103'"],
        ["tags == 'common'", 'id', "address.city != 'nowhere'"],
        ["status == 'closed'", 'placed_on', "buyer == '0195c1a2-7b3e-7f10-9c44-100000000001'"],
        ['', 'placed_on', "tags == 'other'"],
        ["status == 'lost'", '-total', "tags == 'other'"],
    ];

    public function testAPageIsReadThroughAnIndex(): void
    {
        // GIVEN
        $this->define('buyer', [['name' => 'name', 'kind' => 'text', 'max_length' => 50]]);
        $type = $this->define('sale', [
            ['name' => 'buyer', 'kind' => 'reference', 'to' => 'buyer', 'on_delete' => 'cascade', 'required' => true],
            ['name' => 'status', 'kind' => 'choice', 'options' => ['open', 'closed', 'lost'], 'required' => true, 'filterable' => true],
            ['name' => 'total', 'kind' => 'decimal', 'precision' => 10, 'scale' => 2, 'filterable' => true],
            ['name' => 'placed_on', 'kind' => 'date', 'required' => true, 'filterable' => true],
            ['name' => 'note', 'kind' => 'text', 'max_length' => 200],
            ['name' => 'address', 'kind' => 'structure', 'fields' => [
                ['name' => 'city', 'kind' => 'text', 'max_length' => 50, 'filterable' => true, 'classification' => 'public', 'description' => 'A field.'],
                ['name' => 'street', 'kind' => 'text', 'max_length' => 100, 'classification' => 'public', 'description' => 'A field.'],
            ]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20, 'filterable' => true]],
        ], lookups: [['equal' => ['buyer', 'status'], 'sort' => 'placed_on']]);
        $this->fill();
        $reader = new class (self::reader($this->connection, 60)) implements ObjectReader {
            public ?ObjectQuery $asked = null;

            public function __construct(private readonly DbalObjectReader $reader) {}

            public function read(ObjectQuery $query): ObjectViews
            {
                return $this->reader->read($this->asked = $query);
            }

            public function snapshot(\Closure $work): mixed
            {
                return $this->reader->snapshot($work);
            }
        };
        $list = $this->listObjects($reader);
        $unread = [];

        foreach ([...self::LISTS, ...self::LOOKUPS, ...self::PROFILES] as $case) {
            [$filter, $sort] = $case;
            $rows = $case[2] ?? '';
            $who = $rows === '' ? $this->everybody() : Readers::with(['sale' => $rows]);
            $cursor = '';

            foreach (['first', 'second'] as $page) {
                if ($page === 'second' && $cursor === '') {
                    break;
                }

                // WHEN
                $start = microtime(true);
                $answer = $list($who, new TypeName('sale'), new ListParameters('', $filter, $sort, $cursor, new PageSize(50)));
                $milliseconds = (microtime(true) - $start) * 1000;
                $cursor = $answer->next ?? '';
                fwrite(\STDERR, \sprintf("\n%-50s by %-10s %-6s %3d objects %7.1f ms\n", $filter . ($rows === '' ? '' : ' | ' . $rows), $sort, $page, \count($answer->objects), $milliseconds));

                foreach (new ObjectQueryCompiler($this->connection)->compile($reader->asked ?? self::fail('Nothing was read.')) as $part) {
                    $plan = $this->plan($part->setMaxResults(51)->getSQL(), $part->getParameters(), $part->getParameterTypes());
                    fwrite(\STDERR, '    ' . str_replace("\n", "\n    ", $plan) . "\n");

                    if (!$this->usesAnIndex($plan) || (\in_array([$filter, $sort], self::LOOKUPS, true) && !str_contains($plan, 'lk'))) {
                        $unread[] = \sprintf('%s by %s, %s page', $filter, $sort, $page);
                    }
                }
            }
        }

        $list = array_find(iterator_to_array($type->definition->fields), static fn(Field $field): bool => $field instanceof ListField);
        self::assertInstanceOf(ListField::class, $list);
        $entries = new ObjectQueryCompiler($this->connection)->entries($type, $list, ...array_map(static fn(int $number): ObjectId => new ObjectId('0195c1a2-7b3e-7f10-9c44-' . (100_000_000_000 + $number * 9973)), range(1, 100)));
        $plan = $this->plan($entries->getSQL(), $entries->getParameters());
        fwrite(\STDERR, "\nthe lists of a page\n    " . str_replace("\n", "\n    ", $plan) . "\n");

        // THEN
        self::assertSame([], $unread);
        self::assertTrue($this->usesAnIndex($plan), $plan);
        $this->measureConnections($type, $reader);
    }

    private function measureConnections(Type $type, ObjectReader $reader): void
    {
        foreach (['sale' => 'buyer{name}', 'buyer' => 'name,sale{total,status,tags}'] as $name => $select) {
            $start = microtime(true);
            $this->listObjects($reader)($this->everybody(), new TypeName($name), new ListParameters($select, '', '', '', new PageSize(100)));
            fwrite(\STDERR, \sprintf("\n100 of %s with %s %.1f ms\n", $name, $select, (microtime(true) - $start) * 1000));
        }

        foreach (['shown' => [], 'masked' => ['buyer' => 'mask', 'total' => 'mask', 'note' => 'mask', 'address' => 'mask', 'tags' => 'mask']] as $how => $fields) {
            $times = [];

            foreach (range(1, 20) as $_) {
                $start = microtime(true);
                $this->listObjects($reader)(Readers::with(['sale' => $fields === [] ? [] : ['fields' => $fields]]), new TypeName('sale'), new ListParameters('', '', 'placed_on', '', new PageSize(50)));
                $times[] = (microtime(true) - $start) * 1000;
            }

            sort($times);
            fwrite(\STDERR, \sprintf("\n50 sales with everything %s: %.1f ms\n", $how, $times[10]));
        }

        $compiler = new ObjectQueryCompiler($this->connection);
        $owner = $type->definition->fields->owner() ?? self::fail('It has no owner.');
        $dependents = $compiler->dependents(VisibleType::everything($type), $owner, 21, ...array_map(static fn(int $number): ObjectId => new ObjectId('0195c1a2-7b3e-7f10-9c44-' . (100_000_000_000 + $number)), range(1, 100)));
        $plan = $this->plan($dependents->getSQL(), $dependents->getParameters());
        fwrite(\STDERR, "\nwhat depends on the objects of a page\n    " . substr($plan, 0, 500) . "\n");
        self::assertTrue($this->usesAnIndex($plan), $plan);

        $visible = $this->visible()->find(Readers::with(['sale' => "status == 'open' and tags == 'common'"]), new TypeName('sale'));
        $dependents = $compiler->dependents($visible, $owner, 21, ...array_map(static fn(int $number): ObjectId => new ObjectId('0195c1a2-7b3e-7f10-9c44-' . (100_000_000_000 + $number)), range(1, 100)));
        $start = microtime(true);
        $dependents->fetchAllAssociative();
        $milliseconds = (microtime(true) - $start) * 1000;
        fwrite(\STDERR, \sprintf("\nwhat depends on them, with a filter of the profile %.1f ms\n", $milliseconds));
        self::assertLessThan(2000, $milliseconds, 'The entries of a list are collected again for every owner.');
        $plan = $this->plan($dependents->getSQL(), $dependents->getParameters());
        self::assertTrue($this->usesAnIndex($plan), $plan);

        $referrers = new DbalReferrerReader($this->connection, new DbalTypeRepository($this->connection, new TypeDefinitionParser()));

        foreach ([1, 7] as $number) {
            foreach ($referrers->fields(new TypeName('buyer')) as $field) {
                $ids = new ObjectIds(new ObjectId('0195c1a2-7b3e-7f10-9c44-' . (100_000_000_000 + $number)));
                $start = microtime(true);
                $pointing = \count($referrers->pointing($field, $ids, 1001));
                $between = microtime(true);
                $owned = \count($referrers->dependents($field, $ids, false, 1001));
                fwrite(\STDERR, \sprintf("buyer %d: %d pointing %.1f ms, %d dependent %.1f ms\n", $number, $pointing, ($between - $start) * 1000, $owned, (microtime(true) - $between) * 1000));
            }
        }
    }

    public function testObjectsInTheOrderOfAStructureAreNotSorted(): void
    {
        // GIVEN
        $city = ['name' => 'city', 'kind' => 'text', 'max_length' => 50, 'filterable' => true, 'classification' => 'public', 'description' => 'A field.'];
        $type = $this->define('stop', [['name' => 'place', 'kind' => 'structure', 'fields' => [$city]]]);
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::OBJECTS));
        }

        $id = $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", 'CAST(100000000000 + n AS CHAR(12))');
        $id = \sprintf('CAST(%s AS %s)', $id, $platform->getGuidTypeDeclarationSQL([]));

        foreach ([
            'data_stop_objects (id, rev, created_at, created_by, updated_at, updated_by)' => "$id, 1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody'",
            'data_stop_v1 (id)' => $id,
            'data_stop_v1_place (parent_id, city)' => "$id, " . $platform->getConcatExpression("'city '", 'CAST(100000 + n % 20000 * 7919 % 20000 AS CHAR(6))'),
        ] as $table => $values) {
            $this->connection->executeStatement(\sprintf('INSERT INTO %s WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d) SELECT %s FROM numbers', $table, self::OBJECTS, $values));
        }

        foreach ($platform instanceof SQLitePlatform ? [] : ['data_stop_objects', 'data_stop_v1', 'data_stop_v1_place'] as $table) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s %s', $platform instanceof AbstractMySQLPlatform ? 'TABLE' : '', $table))->free();
        }

        $structure = array_find(iterator_to_array($type->definition->fields), static fn(Field $field): bool => $field instanceof StructureField);
        self::assertInstanceOf(StructureField::class, $structure);
        $city = array_find(iterator_to_array($structure->fields), static fn(Field $field): bool => $field instanceof SimpleField);
        self::assertInstanceOf(SimpleField::class, $city);
        $sorted = [];

        foreach ([false, true] as $descending) {
            foreach ([null, new PagePosition(new TextValue('city 103000', new TextMinLength(0), new TextMaxLength(50)), new ObjectId('0195c1a2-7b3e-7f10-9c44-100000500000'))] as $after) {
                // WHEN
                $query = ObjectQuery::page(VisibleType::everything($type), $type->definition->fields, null, new ObjectSort(new LocatedField($city, $structure), $descending), new PageSize(50), $after);

                foreach (new ObjectQueryCompiler($this->connection)->compile($query) as $part) {
                    $plan = $this->plan($part->setMaxResults(51)->getSQL(), $part->getParameters(), $part->getParameterTypes());
                    fwrite(\STDERR, "\n    " . str_replace("\n", "\n    ", $plan) . "\n");

                    if (!$this->usesAnIndex($plan) || str_contains($plan, 'filesort')) {
                        $sorted[] = $plan;
                    }
                }
            }
        }

        // THEN
        self::assertSame([], $sorted);
    }

    private function fill(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::OBJECTS));
        }

        // Twelve digits, as many as the last part of an id has.
        $id = $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", 'CAST(100000000000 + n AS CHAR(12))');
        $id = \sprintf('CAST(%s AS %s)', $id, $platform->getGuidTypeDeclarationSQL([]));
        $day = $platform->getConcatExpression("'2026-'", 'SUBSTR(CAST(101 + n % 12 AS CHAR(3)), 2, 2)', "'-'", 'SUBSTR(CAST(101 + n % 28 AS CHAR(3)), 2, 2)');
        $day = $platform instanceof SQLitePlatform ? $day : \sprintf('CAST(%s AS DATE)', $day);

        $city = $platform->getConcatExpression("'city '", 'SUBSTR(CAST(100000 + n % 20000 * 7919 % 20000 AS CHAR(6)), 2, 5)');

        $word = $platform->getConcatExpression("'word '", 'SUBSTR(CAST(100000 + n % 20000 * 7919 % 20000 AS CHAR(6)), 2, 5)');
        $tags = "INSERT INTO data_sale_v1_tags (parent_id, _position, value) %s SELECT $id, %s FROM numbers WHERE n %% 10 <> 0";

        $buyer = $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", \sprintf('CAST(100000000001 + CASE WHEN n %% 10 = 1 THEN 0 ELSE n %% %d END AS CHAR(12))', self::BUYERS));
        $buyer = \sprintf('CAST(%s AS %s)', $buyer, $platform->getGuidTypeDeclarationSQL([]));
        $meta = "1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody'";
        $buyers = \sprintf('WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d)', self::BUYERS);
        $this->connection->executeStatement("INSERT INTO data_buyer_objects (id, rev, created_at, created_by, updated_at, updated_by) $buyers SELECT $id, $meta FROM numbers");
        $this->connection->executeStatement("INSERT INTO data_buyer_v1 (id, name) $buyers SELECT $id, 'Somebody' FROM numbers");

        foreach ([
            'data_sale_objects (id, rev, created_at, created_by, updated_at, updated_by, owner_id)' => "$id, 1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody', $buyer",
            // One in ten is open, one in a thousand is lost, one in fifty has no total.
            'data_sale_v1 (id, buyer, status, total, placed_on, note)' => "$id, $buyer, CASE WHEN n % 1000 = 7 THEN 'lost' WHEN n % 10 = 3 THEN 'open' ELSE 'closed' END, "
                . "CASE WHEN n % 50 = 9 THEN NULL ELSE (n * 1009 % 1000003) / 100.0 END, $day, 'A sale like any other, with a few words about it.'",
            // One in ten has no address.
            'data_sale_v1_address (parent_id, city, street)' => "$id, CASE WHEN n % 10 = 0 THEN NULL ELSE $city END, CASE WHEN n % 10 = 0 THEN NULL ELSE 'A street 1' END",
        ] as $table => $values) {
            $numbers = \sprintf('WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d)', self::OBJECTS);
            $this->connection->executeStatement(\sprintf('INSERT INTO %s %s SELECT %s FROM numbers', $table, $numbers, $values));
        }

        // A word that 50 objects have, one that a hundred thousand have, and one object in ten without any.
        foreach (["0, $word", "1, CASE WHEN n % 10 = 1 THEN 'common' ELSE 'other' END"] as $entry) {
            $this->connection->executeStatement(\sprintf($tags, \sprintf('WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d)', self::OBJECTS), $entry));
        }

        // The servers do this on their own, some time later. Nothing does it for SQLite.
        foreach ($platform instanceof SQLitePlatform ? [] : ['data_buyer_objects', 'data_buyer_v1', 'data_sale_objects', 'data_sale_v1', 'data_sale_v1_address', 'data_sale_v1_tags'] as $table) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s %s', $platform instanceof AbstractMySQLPlatform ? 'TABLE' : '', $table))->free();
        }
    }

    /**
     * @param array<int<0, max>|string, mixed> $parameters
     * @param array<int<0, max>|string, ArrayParameterType|ParameterType|string|ColumnType> $types
     */
    private function plan(string $sql, array $parameters, array $types = []): string
    {
        $platform = $this->connection->getDatabasePlatform();
        $explain = match (true) {
            $platform instanceof PostgreSQLPlatform => 'EXPLAIN (COSTS OFF) ',
            $platform instanceof SQLitePlatform => 'EXPLAIN QUERY PLAN ',
            default => "SET STATEMENT optimizer_switch = 'materialization=off' FOR EXPLAIN ",
        };

        return implode("\n", array_map(
            static fn(array $row): string => implode(' ', array_filter($row, \is_scalar(...))),
            $this->connection->fetchAllNumeric($explain . $sql, $parameters, $types),
        ));
    }

    private function usesAnIndex(string $plan): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        $whole = match (true) {
            $platform instanceof PostgreSQLPlatform => '/Seq Scan on /',
            $platform instanceof SQLitePlatform => '/SCAN (?!few\b)\w+(?! USING)/',
            default => '/^\d+ [A-Z ]+ \w+ ALL /m',
        };

        return $plan !== '' && preg_match($whole, $plan) === 0;
    }
}
