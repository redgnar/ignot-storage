<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\KeepRevision;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\DbalObjectRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;

final class WriteObjectTest extends ObjectsConformanceTestCase
{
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

    public function testAKeptRevisionHoldsTheWholeContentAndWhoMadeIt(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer'], ['name' => 'note', 'kind' => 'text']], versioned: true);
        $this->write($this->connection, 'order', 2, '{"number": 5}');
        $this->write($this->connection, 'order', 2, '{"number": 6}');

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 1, "note": "ż/\"\\\\ 😀"}', 'anna', '10:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 2}', 'jan', '11:00:00', keepRevision: KeepRevision::No);
        $before = $this->find($type, 1)->revisionKept;
        $this->write($this->connection, 'order', 1, '{"number": 3}', 'ewa', '12:00:00', keepRevision: KeepRevision::No);
        $this->write($this->connection, 'order', 1, '{"number": 3}', 'ola', '13:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 3}', 'ola', '14:00:00');

        // THEN
        self::assertFalse($before);
        self::assertTrue($this->find($type, 1)->revisionKept);
        self::assertSame([1, 2, 1, 2, 3], $this->connection->fetchFirstColumn('SELECT rev FROM data_order_changes ORDER BY seq'));
        self::assertEquals(
            [
                [1, 1, 0, '{"number":1,"note":"ż/\"\\\\ 😀"}', '2026-12-29 09:00:00', 'anna'],
                [3, 1, 0, '{"number":3}', '2026-12-29 11:00:00', 'ewa'],
            ],
            $this->connection->fetchAllNumeric('SELECT rev, type_major, type_minor, content, created_at, created_by FROM data_order_revisions WHERE object_id = ? ORDER BY rev', [self::id(1)]),
        );
    }

    public function testAWriteWhoseRevisionCannotBeKeptLeavesNothing(): void
    {
        // GIVEN
        $type = $this->define('order', self::oneNumber(), versioned: true);
        $this->write($this->connection, 'order', 1, '{"number": 1}');
        $this->connection->insert('data_order_revisions', ['object_id' => self::id(1), 'rev' => 2, 'type_major' => 1, 'type_minor' => 0, 'content' => '{}', 'created_at' => '2026-12-29 12:00:00', 'created_by' => 'nobody']);

        // WHEN
        try {
            $this->write($this->connection, 'order', 1, '{"number": 2}');
            self::fail('A revision was replaced.');
        } catch (WriteInterrupted) {
        }

        // THEN
        self::assertSame(1, $this->find($type, 1)->revision->value);
        self::assertCount(1, $this->changes('order'));
    }

    public function testOfTwoWritersWhoSawTheSameRevisionOneIsRefused(): void
    {
        // GIVEN
        $type = $this->define('order', self::oneNumber());
        $this->write($this->connection, 'order', 1, '{"number": 1}', expected: 0);
        $other = $this->otherConnection();
        $waited = false;

        // WHEN
        $this->write($this->connection, 'order', 1, '{"number": 2}', expected: 1, meanwhile: function () use ($other, &$waited): void {
            try {
                $this->write($other, 'order', 1, '{"number": 3}', expected: 1);
            } catch (WriteInterrupted) {
                $waited = true;
            }
        });

        try {
            $this->write($other, 'order', 1, '{"number": 3}', expected: 1);
            self::fail('The write was accepted.');
        } catch (UnexpectedRevision $refusal) {
            // THEN
            self::assertSame('Revision 1 was expected, and the object is at revision 2.', $refusal->getMessage());
        }

        self::assertTrue($waited);
        self::assertSame(2, $this->find($type, 1)->revision->value);
        self::assertCount(2, $this->changes('order'));
    }

    public function testOfTwoWritersWhoCreateTheSameObjectOneIsRefused(): void
    {
        // GIVEN
        $this->define('order', self::oneNumber());
        $other = $this->otherConnection();
        $attempts = 0;
        $refused = false;

        // WHEN
        try {
            $this->write($this->connection, 'order', 1, '{"number": 2}', expected: 0, meanwhile: function () use ($other, &$attempts): void {
                try {
                    ++$attempts === 1 && $this->write($other, 'order', 1, '{"number": 1}', expected: 0);
                } catch (WriteInterrupted) {
                }
            });
        } catch (UnexpectedRevision) {
            $refused = true;
        }

        // THEN
        self::assertSame(!$this->connection->getDatabasePlatform() instanceof SQLitePlatform, $refused);
        self::assertSame([[1, self::id(1), 'create']], $this->changes('order'));
    }

    public function testARestoreIsAChangeThatCanBeUndone(): void
    {
        // GIVEN
        $type = $this->define('order', self::oneNumber(), versioned: true);
        $this->write($this->connection, 'order', 1, '{"number": 1}', 'anna', '10:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 2}', 'jan', '11:00:00', keepRevision: KeepRevision::No);

        // WHEN
        $restored = $this->restore('order', 1, 1, 'ewa', '12:00:00');
        $again = $this->restore('order', 1, 1, 'ola', '13:00:00');
        $undone = $this->restore('order', 1, 2, 'ola', '14:00:00');

        // THEN
        self::assertSame([3, 3, 4], [$restored, $again, $undone]);
        self::assertSame([4, 'ola'], [$this->find($type, 1)->revision->value, $this->find($type, 1)->changed->by->value]);
        self::assertSame([[1, self::id(1), 'create'], [2, self::id(1), 'update'], [3, self::id(1), 'restore'], [4, self::id(1), 'restore']], $this->changes('order'));
        self::assertEquals(
            [
                [1, '{"number":1}', '2026-12-29 09:00:00', 'anna', null],
                [2, '{"number":2}', '2026-12-29 10:00:00', 'jan', null],
                [3, '{"number":1}', '2026-12-29 11:00:00', 'ewa', 1],
                [4, '{"number":2}', '2026-12-29 13:00:00', 'ola', 2],
            ],
            $this->connection->fetchAllNumeric('SELECT rev, content, created_at, created_by, restored_rev FROM data_order_revisions ORDER BY rev'),
        );
        self::assertEquals(2, $this->connection->fetchOne('SELECT number FROM data_order_v1'));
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

    public function testAnObjectCreatedAfterTheLockWasTakenIsNotFound(): void
    {
        // GIVEN
        $type = $this->define('order', self::oneNumber());
        $creates = new class (fn() => $this->write($this->connection, 'order', 1, '{}'), self::reader($this->connection)) implements ObjectReader {
            /** @param \Closure(): bool $create */
            public function __construct(private readonly \Closure $create, private readonly ObjectReader $objects) {}

            public function read(ObjectQuery $query): ObjectViews
            {
                ($this->create)();

                return $this->objects->read($query);
            }
        };

        // THEN
        self::assertNull(new DbalObjectRepository($this->connection, $creates)->find($type, new ObjectId(self::id(1))));
    }

    public function testTheLargestObjectFits(): void
    {
        // GIVEN
        $this->define('order', array_map(static fn(int $number): array => ['name' => 'f' . $number, 'kind' => 'text'], range(1, 5)), versioned: true);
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
        self::assertEquals(\strlen($document("'")), $this->connection->fetchOne('SELECT LENGTH(content) FROM data_order_revisions WHERE rev = 2'));
    }

    private function find(Type $type, int $number): DataObject
    {
        return new DbalWriteTransaction($this->connection)->run(
            fn(): DataObject => self::repository($this->connection)->find($type, new ObjectId(self::id($number))) ?? self::fail('The object is not there.'),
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
}
