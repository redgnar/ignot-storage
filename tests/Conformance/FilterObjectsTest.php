<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\PageSize;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\DbalObjectReader;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class FilterObjectsTest extends ObjectsConformanceTestCase
{
    public function testEveryConditionAndItsOppositeShareAllObjects(): void
    {
        // GIVEN
        $type = $this->define('order', [
            ['name' => 'text', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
            ['name' => 'order', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'decimal', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2, 'filterable' => true],
            ['name' => 'date', 'kind' => 'date', 'filterable' => true],
            ['name' => 'moment', 'kind' => 'datetime', 'filterable' => true],
            ['name' => 'boolean', 'kind' => 'boolean', 'filterable' => true],
            ['name' => 'choice', 'kind' => 'choice', 'options' => ['b', '10', 'B', '9'], 'filterable' => true],
        ]);

        foreach ([
            '{"text": "a", "order": -9223372036854775808, "decimal": -0.01, "date": "0001-01-01", "moment": "2026-12-31T23:59:59Z", "boolean": false, "choice": "10"}',
            '{"text": "a ", "order": 0, "decimal": 0, "date": "2026-12-31", "moment": "2027-01-01T00:59:59+01:00", "boolean": true, "choice": "9"}',
            '{"text": "A", "order": 10, "decimal": 9999999999999.98, "date": "2027-01-01", "moment": "2027-01-01T00:00:00Z", "choice": "B"}',
            '{"text": "ą", "order": 9223372036854775807, "decimal": 9999999999999.99, "date": "9999-12-31", "choice": "b"}',
            '{}',
        ] as $index => $document) {
            $this->write($this->connection, 'order', $index + 1, $document);
        }

        foreach ([
            "text == 'a'" => [1],
            "text != 'a'" => [2, 3, 4, 5],
            "text > 'a'" => [2, 4],
            "text in ['A', 'ą', '\"; --']" => [3, 4],
            "text == '\\'\\\\?:x'" => [],
            'text == null' => [5],
            'order < 10' => [1, 2],
            'order >= 9223372036854775807' => [4],
            'order not in [0, 10]' => [1, 4, 5],
            'decimal == 9999999999999.99' => [4],
            'decimal < 0' => [1],
            'decimal <= 0.00' => [1, 2],
            "date > '2026-12-31'" => [3, 4],
            "moment == '2027-01-01T01:59:59+02:00'" => [1, 2],
            "moment > '2026-12-31T23:59:59Z'" => [3],
            'boolean' => [2],
            'boolean == false' => [1],
            'boolean != false' => [2, 3, 4, 5],
            'boolean != null' => [1, 2],
            "choice > '9'" => [3, 4],
            "order == 0 or text == 'A' and decimal > 0" => [2, 3],
            "(order == 0 or text == 'A') and decimal > 0" => [3],
        ] as $expression => $numbers) {
            // THEN
            self::assertSame($numbers, $this->found($type, $expression), $expression);
            self::assertSame(array_values(array_diff([1, 2, 3, 4, 5], $numbers)), $this->found($type, \sprintf('not (%s)', $expression)), $expression);
        }

        self::assertSame([4, 3, 5], $this->found($type, 'order > 0 or order == null', '-order'));
        self::assertSame([2, 5], $this->found($type, 'order == 0 or order == null', 'text'));
    }

    public function testEveryConditionOnEveryKindFindsWhatItSays(): void
    {
        // GIVEN
        $kinds = [
            'text' => [['max_length' => 9], '"A"', '"a"', '"ą"'],
            'integer' => [[], '-1', '0', '7'],
            'decimal' => [['precision' => 5, 'scale' => 2], '-0.5', '0', '10.25'],
            'date' => [[], '"2026-01-31"', '"2026-02-01"', '"2027-01-01"'],
            'datetime' => [[], '"2026-12-31T23:59:59+01:00"', '"2026-12-31T23:59:59Z"', '"2027-01-01T00:00:00Z"'],
            'boolean' => [[], 'false', 'true', 'true'],
            'choice' => [['options' => ['b', 'a', 'B']], '"B"', '"a"', '"b"'],
        ];
        $fields = [];
        $objects = [1 => [], 2 => [], 3 => [], 4 => []];

        foreach ($kinds as $kind => [$options, $low, $middle, $high]) {
            $fields[] = ['name' => 'a_' . $kind, 'kind' => $kind, 'filterable' => true] + $options;

            foreach ([1 => $low, 2 => $middle, 3 => $high] as $number => $value) {
                $objects[$number][] = \sprintf('"a_%s": %s', $kind, $value);
            }
        }

        $type = $this->define('order', $fields);

        foreach ($objects as $number => $members) {
            $this->write($this->connection, 'order', $number, '{' . implode(',', $members) . '}');
        }

        foreach ($kinds as $kind => [, $low, $middle, $high]) {
            // Object 4 has no value. A boolean has no third one, so object 3 has the value of object 2.
            $places = [1 => 1, 2 => 2, 3 => $middle === $high ? 2 : 3, 4 => null];

            foreach (self::conditions('a_' . $kind, $low, $middle, $high) as $condition => $holds) {
                // THEN
                self::assertSame(array_keys(array_filter($places, $holds)), $this->found($type, $condition), $condition);
                self::assertSame(array_keys(array_filter($places, static fn(?int $place): bool => !$holds($place))), $this->found($type, "not ($condition)"), "not ($condition)");
            }
        }
    }

    public function testEveryTwoConditionsAreJoinedAsTheySay(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'a', 'kind' => 'integer', 'filterable' => true], ['name' => 'b', 'kind' => 'integer', 'filterable' => true]]);
        $objects = [];

        foreach ([1, 2, 3, null] as $a) {
            foreach ([1, 2, 3, null] as $b) {
                $objects[\count($objects) + 1] = [$a, $b];
                $this->write($this->connection, 'order', \count($objects), json_encode(['a' => $a, 'b' => $b], \JSON_THROW_ON_ERROR));
            }
        }

        foreach (self::conditions('a', '1', '2', '3') as $left => $leftHolds) {
            foreach (self::conditions('b', '1', '2', '3') as $right => $rightHolds) {
                foreach ([
                    "$left and $right" => static fn(bool $first, bool $second): bool => $first && $second,
                    "$left or $right" => static fn(bool $first, bool $second): bool => $first || $second,
                    "not ($left) and $right" => static fn(bool $first, bool $second): bool => !$first && $second,
                    "$left or not ($right)" => static fn(bool $first, bool $second): bool => $first || !$second,
                    "not ($left and $right)" => static fn(bool $first, bool $second): bool => !($first && $second),
                    "not ($left or $right)" => static fn(bool $first, bool $second): bool => !($first || $second),
                ] as $filter => $holds) {
                    // THEN
                    $expected = array_filter($objects, static fn(array $object): bool => $holds($leftHolds($object[0]), $rightHolds($object[1])));
                    self::assertSame(array_keys($expected), $this->found($type, $filter), $filter);
                }
            }
        }
    }

    public function testTheLargestFilterIsAnswered(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'n', 'kind' => 'integer', 'filterable' => true]]);
        $this->write($this->connection, 'order', 1, '{"n": 50}');
        $nested = str_repeat('n < 9 or (n > 9 and (', 32);

        // THEN
        self::assertSame([1], $this->found($type, 'n in [' . implode(',', range(1, 100)) . ']'));
        self::assertSame([1], $this->found($type, substr($nested, 0, -\strlen(' and (')) . str_repeat(')', 63)));
    }

    public function testAPageThatTakesTooLongIsInterrupted(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'n', 'kind' => 'integer', 'filterable' => true]]);
        $query = ObjectQuery::page($type, $type->definition->fields, null, new ObjectSort(), new PageSize(1), null);
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof SQLitePlatform) {
            // Nothing can interrupt it there.
            self::assertCount(0, self::reader($this->connection)->read($query));

            return;
        }

        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->executeStatement($platform instanceof PostgreSQLPlatform ? 'LOCK TABLE data_order_v1' : 'LOCK TABLES data_order_v1 WRITE');

        try {
            // WHEN
            self::reader($this->connection, 1)->read($query);
            self::fail('The page was read.');
        } catch (ReadInterrupted) {
            // THEN
            self::assertFalse($this->connection->isTransactionActive());
        } finally {
            $other->close();
        }

        self::assertCount(0, self::reader($this->connection, 1)->read($query));
        self::assertEquals(0, $this->connection->fetchOne($platform instanceof PostgreSQLPlatform ? 'SHOW statement_timeout' : 'SELECT @@max_statement_time'));
    }

    public function testThePartsOfAPageShareItsTime(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'n', 'kind' => 'integer', 'filterable' => true]]);
        $statements = [];
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->connection->getDatabasePlatform());
        $connection->method('transactional')->willReturnCallback(static fn(\Closure $work): mixed => $work());
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(static function (string $sql) use (&$statements): array {
            $statements[] = $sql;
            usleep(300_000);

            return [];
        });
        $fields = $type->definition->fields;
        $sort = new ObjectSort(self::sorted($fields, 'n'));

        // WHEN
        new DbalObjectReader($connection, new ObjectQueryCompiler($this->connection), 1)->read(ObjectQuery::page($type, $fields, null, $sort, new PageSize(1), null));

        // THEN
        preg_match_all('/(?:statement_timeout|max_statement_time) = ([0-9.]+)/', implode("\n", $statements), $limits);
        $limits = array_map(floatval(...), $limits[1]);

        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::assertSame([], $limits);

            return;
        }

        self::assertCount(2, $limits);
        self::assertLessThanOrEqual(0.7 * $limits[0] * 1.05, $limits[1]);
    }

    /**
     * Every condition there is, with what it says about the place of a value: 1, 2, 3, or null for none.
     *
     * @return array<string, \Closure(?int): bool>
     */
    private static function conditions(string $field, string $low, string $middle, string $high): array
    {
        $third = $middle === $high ? 2 : 3;

        return [
            "$field == $middle" => static fn(?int $place): bool => $place === 2,
            "$field != $middle" => static fn(?int $place): bool => $place !== 2,
            "$field < $middle" => static fn(?int $place): bool => $place !== null && $place < 2,
            "$field <= $middle" => static fn(?int $place): bool => $place !== null && $place <= 2,
            "$field > $middle" => static fn(?int $place): bool => $place !== null && $place > 2,
            "$field >= $middle" => static fn(?int $place): bool => $place !== null && $place >= 2,
            "$field in [$middle]" => static fn(?int $place): bool => $place === 2,
            "$field in [$low, $high]" => static fn(?int $place): bool => $place === 1 || $place === $third,
            "$field not in [$middle]" => static fn(?int $place): bool => $place !== 2,
            "$field not in [$low, $high]" => static fn(?int $place): bool => $place !== 1 && $place !== $third,
            "$field == null" => static fn(?int $place): bool => $place === null,
            "$field != null" => static fn(?int $place): bool => $place !== null,
        ];
    }

    /** @return list<int> */
    private function found(Type $type, string $expression, string $sort = ''): array
    {
        $fields = $type->definition->fields;
        $numbers = [];
        $field = self::sorted($fields, ltrim($sort, '-'));
        $query = ObjectQuery::page($type, $fields, FilterParser::parse($expression, $fields), new ObjectSort($field, str_starts_with($sort, '-')), new PageSize(100), null);

        foreach (self::reader($this->connection)->read($query) as $object) {
            $numbers[] = (int) substr($object->id->value, -12);
        }

        return $numbers;
    }

    private static function sorted(Fields $fields, string $path): ?LocatedField
    {
        $field = LocatedField::find($fields, $path);

        return $field instanceof LocatedField ? $field : null;
    }
}
