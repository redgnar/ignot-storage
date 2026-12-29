<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\WriteObject;
use App\Application\Types\DefineType;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalObjectRepository;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalTypeTables;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class WriteObjectTest extends ConformanceTestCase
{
    /** @var list<TypeName> */
    private array $defined = [];

    protected function tearDown(): void
    {
        foreach ($this->defined as $name) {
            new DbalTypeTables($this->connection)->drop($name, new MajorVersion(1));
        }

        parent::tearDown();
    }

    #[DataProvider('documents')]
    public function testWhatWasWrittenIsReadBackAndWritingItAgainChangesNothing(string $document): void
    {
        // GIVEN
        $type = $this->define('order', [
            ['name' => 'text', 'kind' => 'text'],
            ['name' => 'order', 'kind' => 'integer'],
            ['name' => 'decimal', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2],
            ['name' => 'fraction', 'kind' => 'decimal', 'precision' => 15, 'scale' => 15],
            ['name' => 'date', 'kind' => 'date'],
            ['name' => 'moment', 'kind' => 'datetime'],
            ['name' => 'boolean', 'kind' => 'boolean', 'filterable' => true],
            ['name' => 'choice', 'kind' => 'choice', 'options' => ['a', '1']],
            ['name' => 'address', 'kind' => 'external_address'],
        ]);

        // WHEN
        $created = $this->write($this->connection, 'order', 1, $document);
        $again = $this->write($this->connection, 'order', 1, $document);

        // THEN
        self::assertSame([true, false], [$created, $again]);
        self::assertSame([[1, self::id(1), 'create']], $this->changes('order'));
        self::assertSame(1, $this->find($type, 1)->revision->value);
    }

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        yield 'nothing' => ['{}'];
        yield 'ordinary values' => ['{"text": "żółć 😀\u0001\n", "order": 5, "decimal": 1.5, "fraction": 0.1, "date": "2026-12-31", "moment": "2026-12-31T23:59:59+02:00", "boolean": true, "choice": "1", "address": "https://example.com/ą"}'];
        yield 'the lowest values' => ['{"text": "", "order": -9223372036854775808, "decimal": -9999999999999.99, "fraction": -0.999999999999999, "date": "0001-01-01", "moment": "0001-01-01T00:00:00Z", "boolean": false}'];
        yield 'the highest values' => ['{"text": " ", "order": 9223372036854775807, "decimal": 9999999999999.99, "fraction": 0.000000000000001, "date": "9999-12-31", "moment": "9999-12-31T23:59:59Z"}'];
        yield 'texts that look like something else' => ['{"text": "1e1", "decimal": 100000, "moment": "2026-03-29T02:30:00Z"}'];
    }

    public function testAValueAtTheEndOfItsRangeIsStillInItWhenReadBack(): void
    {
        // GIVEN
        $this->define('order', [
            ['name' => 'text', 'kind' => 'text', 'min_length' => 2],
            ['name' => 'integer', 'kind' => 'integer', 'min' => 0],
            ['name' => 'decimal', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2, 'min' => 0.1, 'max' => 9999999999999.99],
            ['name' => 'low', 'kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => 0.1],
            ['name' => 'date', 'kind' => 'date', 'max' => '2026-12-31'],
            ['name' => 'moment', 'kind' => 'datetime', 'min' => '2026-01-01T00:00:00+01:00'],
        ]);
        $document = '{"text": "a ", "integer": 0, "decimal": 9999999999999.99, "low": 0.1, "date": "2026-12-31", "moment": "2025-12-31T23:00:00Z"}';

        // WHEN
        $this->write($this->connection, 'order', 1, $document);
        $created = $this->write($this->connection, 'order', 1, $document);

        // THEN
        self::assertFalse($created);
        self::assertCount(1, $this->changes('order'));
    }

    public function testEveryChangeOfATypeHasTheNextNumber(): void
    {
        // GIVEN
        $order = $this->define('order', self::oneNumber());
        $customer = $this->define('customer', self::oneNumber());

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 1}', 'anna', '10:00:00');
        $this->write($this->connection, 'order', 2, '{"number": 1}');
        $this->write($this->connection, 'customer', 1, '{"number": 1}');
        $this->write($this->connection, 'order', 1, '{"number": 2}', 'jan', '12:30:00');
        $this->write($this->connection, 'order', 1, '{}', 'ola', '12:45:00');

        // THEN
        self::assertSame([[1, self::id(1), 'create'], [2, self::id(2), 'create'], [3, self::id(1), 'update'], [4, self::id(1), 'update']], $this->changes('order'));
        self::assertSame([[1, self::id(1), 'create']], $this->changes('customer'));
        self::assertSame(1, $this->find($customer, 1)->revision->value);
        $object = $this->find($order, 1);
        self::assertSame(3, $object->revision->value);
        self::assertNull($object->content->valueOf(new FieldName('number')));
        // The clock of the test is an hour ahead of UTC.
        self::assertSame(['anna', '2026-12-29T09:00:00+00:00'], [$object->created->by->value, $object->created->at->format(\DATE_ATOM)]);
        self::assertSame(['ola', '2026-12-29T11:45:00+00:00'], [$object->changed->by->value, $object->changed->at->format(\DATE_ATOM)]);
    }

    public function testAnInterruptedWriteLeavesNothing(): void
    {
        // GIVEN
        $this->define('order', self::oneNumber());
        $this->connection->executeStatement('DROP TABLE data_order_changes');

        // WHEN
        try {
            $this->write($this->connection, 'order', 1, '{"number": 1}');
            self::fail('The change was recorded.');
        } catch (TableNotFoundException) {
        }

        // THEN
        self::assertEquals([0, 0, 0], [
            $this->connection->fetchOne('SELECT COUNT(*) FROM data_order_objects'),
            $this->connection->fetchOne('SELECT COUNT(*) FROM data_order_v1'),
            $this->connection->fetchOne('SELECT last_change FROM types'),
        ]);
    }

    public function testAWriteWaitsOnlyForItsOwnObject(): void
    {
        // GIVEN
        $this->define('order', self::oneNumber());
        $other = $this->otherConnection();
        $written = [];

        // WHEN
        $this->write($this->connection, 'order', 2, '{"number": 1}', meanwhile: function () use ($other, &$written): void {
            try {
                $written[] = $this->write($other, 'order', 3, '{"number": 1}');
            } catch (WriteInterrupted) {
                $written[] = 'interrupted';
            }
        });

        // THEN
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        self::assertSame([$sqlite ? 'interrupted' : true], $written);
        self::assertSame($sqlite ? [[1, self::id(2), 'create']] : [[1, self::id(3), 'create'], [2, self::id(2), 'create']], $this->changes('order'));
    }

    public function testTwoWritesDoNotChangeOneObjectAtOnce(): void
    {
        // GIVEN
        $type = $this->define('order', self::oneNumber());
        $this->write($this->connection, 'order', 1, '{"number": 1}');
        $other = $this->otherConnection();
        $interrupted = false;

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 2}', meanwhile: function () use ($other, &$interrupted): void {
            try {
                $this->write($other, 'order', 1, '{"number": 3}');
            } catch (WriteInterrupted) {
                $interrupted = true;
            }
        });

        // THEN
        self::assertTrue($interrupted);
        self::assertSame(2, $this->find($type, 1)->revision->value);
        self::assertCount(2, $this->changes('order'));
    }

    public function testAWriteThatFindsItsObjectCreatedMeanwhileChangesIt(): void
    {
        // GIVEN
        $this->define('order', self::oneNumber());
        $other = $this->otherConnection();
        $attempts = 0;

        // WHEN
        $created = $this->write($this->connection, 'order', 1, '{"number": 2}', meanwhile: function () use ($other, &$attempts): void {
            try {
                ++$attempts === 1 && $this->write($other, 'order', 1, '{"number": 1}');
            } catch (WriteInterrupted) {
            }
        });

        // THEN
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        self::assertSame($sqlite, $created);
        self::assertSame($sqlite ? 1 : 2, $attempts);
        self::assertSame($sqlite ? [[1, self::id(1), 'create']] : [[1, self::id(1), 'create'], [2, self::id(1), 'update']], $this->changes('order'));
    }

    public function testTheLargestObjectFits(): void
    {
        // GIVEN
        $this->define('order', array_map(static fn(int $number): array => ['name' => 'f' . $number, 'kind' => 'text'], range(1, 5)));
        // Every character is escaped on its way to MariaDB.
        $text = str_repeat("'", 838_850);
        $document = static fn(string $last): string => json_encode(['f1' => $text, 'f2' => $text, 'f3' => $text, 'f4' => $text, 'f5' => $text . $last], \JSON_THROW_ON_ERROR);
        self::assertGreaterThan(ObjectDocument::MAX_BYTES - 100, \strlen($document('')));

        // WHEN
        $this->write($this->connection, 'order', 1, $document(''));
        $this->write($this->connection, 'order', 1, $document("'"));

        // THEN
        self::assertCount(2, $this->changes('order'));
        self::assertSame(838_851, $this->connection->fetchOne('SELECT LENGTH(f5) FROM data_order_v1'));
    }

    /** @param list<array<string, mixed>> $fields */
    private function define(string $name, array $fields): Type
    {
        $fields = array_map(static fn(array $field): array => $field + ['classification' => 'public', 'description' => 'A field.'], $fields);
        $definition = new TypeDefinitionParser()->parse(json_encode(['name' => $name, 'description' => 'A type.', 'fields' => $fields], \JSON_THROW_ON_ERROR));
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $this->defined[] = $definition->name;
        new DefineType(new DbalDefinitionLock($this->connection), $types, new DbalTypeTables($this->connection), new MockClock())($definition);

        return $types->find($definition->name) ?? self::fail('The type is not there.');
    }

    /** @param (callable(): void)|null $meanwhile what happens after the write found what is stored */
    private function write(Connection $connection, string $type, int $number, string $json, string $caller = 'somebody', string $time = '12:00:00', ?callable $meanwhile = null): bool
    {
        $clock = new class ('2026-12-29 ' . $time . ' +01:00', $meanwhile) implements ClockInterface {
            /** @param (callable(): void)|null $meanwhile */
            public function __construct(private readonly string $now, private readonly mixed $meanwhile) {}

            public function now(): \DateTimeImmutable
            {
                if ($this->meanwhile !== null) {
                    ($this->meanwhile)();
                }

                return new \DateTimeImmutable($this->now);
            }
        };

        return new WriteObject(
            new GetType(new DbalTypeRepository($connection, new TypeDefinitionParser())),
            new DbalWriteTransaction($connection, 1),
            new DbalObjectRepository($connection),
            $clock,
        )(new TypeName($type), new ObjectId(self::id($number)), new ObjectDocument($json), new CallerIdentity($caller));
    }

    private function otherConnection(): Connection
    {
        return DriverManager::getConnection($this->connection->getParams());
    }

    private function find(Type $type, int $number): DataObject
    {
        return new DbalWriteTransaction($this->connection)->run(
            fn(): DataObject => new DbalObjectRepository($this->connection)->find($type, new ObjectId(self::id($number))) ?? self::fail('The object is not there.'),
        );
    }

    /** @return list<array{int, string, string}> */
    private function changes(string $type): array
    {
        /** @var list<array{seq: int|numeric-string, object_id: string, operation: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT seq, object_id, operation FROM data_%s_changes ORDER BY seq', $type));

        return array_map(static fn(array $row): array => [(int) $row['seq'], $row['object_id'], $row['operation']], $rows);
    }

    /** @return list<array<string, mixed>> */
    private static function oneNumber(): array
    {
        return [['name' => 'number', 'kind' => 'integer', 'filterable' => true]];
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
