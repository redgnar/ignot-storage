<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ObjectChange;
use App\Application\PageSize;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Connection;

final class ChangesTest extends ObjectsConformanceTestCase
{
    public function testChangesAreListedInTheirOrder(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer']], versioned: true);
        $changes = new DbalChangeReader($this->connection);
        $before = $changes->newest($type);
        $this->write($this->connection, 'order', 2, '{"number": 1}', time: '10:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 1}');
        $this->write($this->connection, 'order', 2, '{"number": 2}');
        $this->restore('order', 2, 1, 'anna', '12:00:00');

        foreach (range(5, 11) as $number) {
            $this->write($this->connection, 'order', 1, \sprintf('{"number": %d}', $number));
        }

        // THEN
        self::assertNull($before);
        self::assertSame([[1, 'create', self::id(2)], [2, 'create', self::id(1)], [3, 'update', self::id(2)], [4, 'restore', self::id(2)]], self::listed($this->connection, $type, 3));
        self::assertSame([9, 10, 11], array_column(self::listed($this->connection, $type, 100, 8), 0));
        self::assertSame([], self::listed($this->connection, $type, 100, 11));
        self::assertSame(11, $changes->newest($type)?->value);
        $first = $changes->list($type, new PageSize(2), null);
        self::assertSame(['2026-12-29T09:00:00+00:00'], array_map(static fn(ObjectChange $change): string => $change->at->format(\DATE_ATOM), iterator_to_array($first->first(new PageSize(1)))));
        self::assertSame([1, 1, 2], array_map(static fn(ObjectChange $change): int => $change->revision->value, iterator_to_array($first)));
    }

    public function testANumberIsNotSeenBeforeTheOnesBelowIt(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer']]);
        $other = $this->otherConnection();
        $content = ObjectContentParser::parse($type->definition->fields, '{"number": 1}');
        $object = DataObject::create(new ObjectId(self::id(1)), $content, new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable()), false);

        // WHEN
        $meanwhile = new DbalWriteTransaction($this->connection)->run(function () use ($type, $object, $other): array {
            self::repository($this->connection)->save($type, $object);

            try {
                $this->write($other, 'order', 2, '{"number": 1}');
                self::fail('A later change was committed first.');
            } catch (WriteInterrupted) {
                return self::listed($other, $type, 100);
            }
        });
        $this->write($other, 'order', 2, '{"number": 1}');

        // THEN
        self::assertSame([], $meanwhile);
        self::assertSame([[1, 'create', self::id(1)], [2, 'create', self::id(2)]], self::listed($this->connection, $type, 100));
    }

    public function testAReaderMissesNothingWhileOthersWrite(): void
    {
        // GIVEN
        $type = $this->define('order', [['name' => 'number', 'kind' => 'integer']]);
        $server = new RunningServer();
        $seen = $statuses = [];

        try {
            // WHEN
            foreach (range(1, 10) as $round) {
                $writes = array_map(static fn(int $number): array => ['/objects/order/' . self::id($number), \sprintf('{"number": %d}', $round)], range(1, 12));
                array_push($statuses, ...$server->writeAtOnce($writes, function () use ($type, &$seen): void {
                    array_push($seen, ...array_column(self::listed($this->connection, $type, 100, array_last($seen) ?? 0), 0));
                }));
            }
        } finally {
            $server->stop();
        }

        array_push($seen, ...array_column(self::listed($this->connection, $type, 100, array_last($seen) ?? 0), 0));

        // THEN
        self::assertSame([201 => 12, 204 => 108], array_count_values($statuses));
        self::assertSame(range(1, 120), $seen);
    }

    /** @return list<array{int, string, string}> */
    private static function listed(Connection $connection, Type $type, int $size, int $after = 0): array
    {
        return array_values(array_map(
            static fn(ObjectChange $change): array => [$change->number->value, $change->operation->value, $change->id->value],
            iterator_to_array(new DbalChangeReader($connection)->list($type, new PageSize($size), $after === 0 ? null : new ChangeNumber($after))),
        ));
    }
}
