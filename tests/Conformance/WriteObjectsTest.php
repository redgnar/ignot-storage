<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Exception\WritesRefused;
use App\Application\Objects\ObjectChange;
use App\Application\Objects\WriteFinding;
use App\Application\Objects\WrittenObject;
use App\Application\PageSize;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalReferenceTargets;
use App\UserInterface\Http\Objects\WriteObjectsRequestResolver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;

/** Units, contracts that keep them, desks that go with them and notes that only lose them. */
final class WriteObjectsTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $unit = static fn(string $rule): array => ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => $rule, 'required' => $rule === 'cascade'];
        $this->define('unit', [['name' => 'number', 'kind' => 'integer']], versioned: true, audited: true);
        $this->define('contract', [['name' => 'number', 'kind' => 'integer'], ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer']], $unit('refuse')], versioned: true);
        $this->define('desk', [['name' => 'number', 'kind' => 'integer'], $unit('cascade')], audited: true);
        $this->define('note', [['name' => 'number', 'kind' => 'integer'], $unit('clear')]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testObjectsOfSeveralTypesAreWrittenTogether(): void
    {
        // GIVEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 1), self::put('unit', 2, 1), self::put('desk', 1, 1, 1), self::put('note', 1, 1, 1), self::put('contract', 1, 1, 1)));

        // WHEN
        $written = $this->writeTogether($this->connection, self::writes(self::put('contract', 1, 2, 3), self::put('unit', 3, 1), self::gone('unit', 1), self::put('desk', 2, 1, 2), self::put('unit', 2, 7)));

        // THEN
        self::assertSame(['contract 2', 'unit 1', 'unit 2', 'desk 1', 'unit 2'], array_map(static fn(WrittenObject $one): string => $one->key->type->value . ' ' . $one->revision->value, iterator_to_array($written, false)));
        self::assertSame(\sprintf('{"number":2,"unit":"%s"}', self::id(3)), $this->contentOf('contract', 1));
        self::assertSame([null, null, '{"number":1}', '{"number":7}'], [$this->contentOf('unit', 1), $this->contentOf('desk', 1), $this->contentOf('note', 1), $this->contentOf('unit', 2)]);
        self::assertSame(['1 create 1', '2 create 2', '3 create 3', '4 delete 1', '5 update 2'], $this->changes('unit'));
        self::assertSame(['1 create 1', '2 delete 1', '3 create 2'], $this->changes('desk'));
        self::assertSame(['1 create 1', '2 update 1'], $this->changes('note'));
    }

    public function testNothingIsWrittenWhenOneOfThemIsRefused(): void
    {
        // GIVEN
        $this->write($this->connection, 'unit', 1, '{"number": 1}');

        try {
            // WHEN
            $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 2), self::gone('unit', 9), self::put('contract', 1, 1, 8)));
            self::fail('They were written.');
        } catch (WritesRefused $refusal) {
            // THEN
            self::assertSame(['/writes/1/delete/id'], array_map(static fn(WriteFinding $one): string => $one->at->toString(), iterator_to_array($refusal->findings, false)));
        }

        self::assertSame(['1 create 1'], $this->changes('unit'));
        self::assertNull($this->contentOf('contract', 1));
    }

    public function testASecondTryBeginsFromTheStart(): void
    {
        // GIVEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 1), self::put('desk', 1, 1, 1)));
        $tries = 0;
        $objects = $this->interrupted(static function () use (&$tries): void {
            if (++$tries === 1) {
                throw new DeadlockException(new class ('A deadlock.', '40001') extends AbstractException {}, null);
            }
        });

        // WHEN
        $written = $this->writeTogether($this->connection, self::writes(self::put('unit', 2, 1), self::gone('unit', 1), self::put('note', 1, 1, 2)), objects: $objects);

        // THEN
        self::assertSame(2, $tries);
        self::assertSame([1, 2, 1], array_map(static fn(WrittenObject $one): int => $one->revision->value, iterator_to_array($written, false)));
        self::assertSame(['1 create 1', '2 create 2', '3 delete 1'], $this->changes('unit'));
        self::assertSame(['1 create 1', '2 delete 1'], $this->changes('desk'));
        self::assertSame(['1 create 1'], $this->changes('note'));
    }

    public function testNoTypeOfThemChangesMeanwhile(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $refused = [];
        $change = fn(string $type): Type => $this->changeType(self::definitionOf($type, [['name' => 'number', 'kind' => 'integer'], ['name' => 'more', 'kind' => 'integer'], ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => $type === 'desk' ? 'cascade' : 'clear', 'required' => $type === 'desk']], audited: $type === 'desk'), $other, 1);

        // WHEN
        $this->writeTogether($this->connection, self::writes(self::put('note', 1, 1), self::put('unit', 1, 1), self::put('desk', 1, 1, 1)), function () use ($change, &$refused): void {
            foreach (['note', 'desk'] as $type) {
                try {
                    $change($type);
                } catch (DefinitionLockTaken) {
                    $refused[] = $type;
                }
            }
        });

        // THEN
        self::assertSame(['note', 'desk'], $refused);
        self::assertSame(['1.1', '1.1'], [$change('note')->version->toString(), $change('desk')->version->toString()]);
        $other->close();
    }

    public function testAnObjectSomebodyElseIsWritingIsWaitedFor(): void
    {
        // GIVEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 1), self::put('unit', 2, 1)));
        $other = $this->otherConnection();
        $interrupted = false;

        // WHEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 2, 2), self::put('unit', 1, 2)), function () use ($other, &$interrupted): void {
            try {
                $this->write($other, 'unit', 1, '{"number": 3}');
            } catch (WriteInterrupted) {
                $interrupted = true;
            }
        });
        $other->close();

        // THEN
        self::assertTrue($interrupted);
        self::assertSame('{"number":2}', $this->contentOf('unit', 1));
    }

    /** Also when the request names most of the objects there are, and it would be as cheap to look at them all. */
    public function testAnObjectThatIsNotNamedIsNotWaitedFor(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // It has one lock for everything.
            $this->expectException(WriteInterrupted::class);
        }

        // GIVEN
        $all = static fn(int $value): string => self::writes(...array_map(static fn(int $number): string => self::put('unit', $number, $value), range(1, 1000)));
        $this->writeTogether($this->connection, $all(1));
        $other = $this->otherConnection();

        // WHEN
        $this->write($other, 'unit', 1001, '{"number": 1}');
        $this->write($other, 'unit', 1001, '{"number": 2}', meanwhile: function () use ($all): void {
            $this->writeTogether($this->connection, $all(2));
        });

        // THEN
        $other->close();
        self::assertSame(['{"number":2}', '{"number":2}'], [$this->contentOf('unit', 1), $this->contentOf('unit', 1001)]);
    }

    /** The database itself says whether two of them waited for each other; a second try would hide it. */
    public function testWritersInEveryOrderNeverWaitForEachOther(): void
    {
        // GIVEN
        $numbers = range(1, 20);
        $types = ['unit', 'contract', 'desk', 'note'];
        // Whoever still has to create what somebody else already locks can meet them in the other order, and is tried again.
        $this->writeTogether($this->connection, self::all($types, $numbers, 1));
        $this->server = new RunningServer('http.pool.num_workers=8');
        $before = $this->deadlocks();
        $statuses = [];

        // WHEN
        foreach (range(1, 15) as $round) {
            $doomed = 100 + $round;
            $this->writeTogether($this->connection, self::writes(self::put('unit', $doomed, 1), self::put('desk', $doomed, 1, $doomed), self::put('note', $doomed, 1, $doomed)));
            $writes = [
                ['/writes', self::all($types, $numbers, $round * 10), 'POST'],
                ['/writes', self::all(array_reverse($types), array_reverse($numbers), $round * 10 + 1), 'POST'],
                // Both go, and a single write holds one of them and wants the other.
                ['/writes', self::writes(self::gone('unit', $doomed), self::put('unit', 1, $round)), 'POST'],
                ['/objects/note/' . self::id($doomed), \sprintf('{"number": 5, "unit": "%s"}', self::id($doomed))],
                ['/objects/desk/' . self::id(1), \sprintf('{"number": %d, "unit": "%s"}', $round, self::id(20))],
                ['/objects/contract/' . self::id(20), \sprintf('{"number": %d, "unit": "%s"}', $round, self::id(1))],
                ['/objects/unit/' . self::id($doomed), '', 'DELETE'],
            ];
            array_push($statuses, ...$this->server->writeAtOnce($writes, static function (): void {}));
        }

        // THEN
        // A note can lose its unit before it is written, and then that unit is not there.
        self::assertSame([], array_diff($statuses, [200, 201, 204, 422]));
        self::assertLessThanOrEqual(15, array_count_values($statuses)[422] ?? 0);
        self::assertSame($before, $this->deadlocks());
    }

    /** More than PostgreSQL and MariaDB take in one statement. */
    public function testARequestPointsAtAsManyObjectsAsItHasRoomFor(): void
    {
        // GIVEN
        $this->define('tree', [['name' => 'near', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'tree']]]);
        $put = static fn(int $number): string => \sprintf('{"put": {"type": "tree", "id": "%s", "content": {"near": [%s]}}}', self::id($number), implode(',', array_map(static fn(int $near): string => '"' . self::id($number * 1000 + $near) . '"', range(0, 999))));
        $refusal = null;

        // WHEN
        try {
            $this->writeTogether($this->connection, self::writes(...array_map($put, range(1, 70))));
        } catch (WritesRefused $refusal) {
        }

        // THEN
        self::assertNotNull($refusal);

        foreach ($refusal->findings as $finding) {
            self::assertSame('object.no_such_target', $finding->code);
        }
    }

    public function testTheSameNewObjectsAreMadeOnceWhateverTheirOrder(): void
    {
        // GIVEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 1)));
        $this->server = new RunningServer();
        $before = $this->deadlocks();
        $statuses = [];

        // WHEN
        foreach (range(1, 20) as $round) {
            $writes = [self::put('unit', 200 + $round, 1), self::put('desk', 200 + $round, 1, 1), self::put('unit', 300 + $round, 1), self::put('contract', 200 + $round, 1)];
            array_push($statuses, ...$this->server->writeAtOnce([['/writes', self::writes(...$writes), 'POST'], ['/writes', self::writes(...array_reverse($writes)), 'POST']], static function (): void {}));
        }

        // THEN
        self::assertSame([200 => 40], array_count_values($statuses));
        self::assertCount(41, $this->changes('unit'));
        self::assertCount(20, $this->changes('desk'));
        self::assertSame($before, $this->deadlocks());
    }

    /**
     * What a single write of a note does, one step after the other, while the unit it points at is being deleted.
     *
     * @param non-empty-string $method
     */
    #[DataProvider('deletions')]
    public function testADeletionWaitsForWhatPointsAtAnObjectBeforeItTakesTheObject(string $method, string $uri, string $body): void
    {
        // GIVEN
        $this->writeTogether($this->connection, self::writes(self::put('unit', 1, 1), self::put('note', 1, 1, 1)));
        $held = null;

        // WHEN
        $status = $this->meet(
            [$uri, $body, $method],
            fn(Connection $note) => self::repository($note)->lock($this->type('note'), new ObjectIds(new ObjectId(self::id(1))), false),
            static function (Connection $note) use (&$held): void {
                $held = new DbalReferenceTargets($note)->hold(new TypeName('unit'), new ObjectIds(new ObjectId(self::id(1))));
            },
        );

        // THEN
        self::assertCount(1, $held ?? []);
        self::assertContains($status, [200, 204]);
        self::assertSame('{"number":1}', $this->contentOf('note', 1));
    }

    /** @return iterable<string, array{non-empty-string, string, string}> */
    public static function deletions(): iterable
    {
        yield 'alone' => ['DELETE', '/objects/unit/' . self::id(1), ''];
        yield 'with others' => ['POST', '/writes', self::writes(self::gone('unit', 1), self::put('unit', 2, 1))];
    }

    public function testTheNumbersOfChangesAreTakenInOneOrder(): void
    {
        // GIVEN
        $count = static fn(string $type): \Closure => static fn(Connection $other) => $other->executeStatement('UPDATE types SET last_change = last_change WHERE name = ?', [$type]);

        // WHEN
        $status = $this->meet(['/writes', self::writes(self::put('note', 1, 1), self::put('contract', 1, 1)), 'POST'], $count('contract'), $count('note'));

        // THEN
        self::assertSame(200, $status);
    }

    public function testNewObjectsAreMadeInOneOrder(): void
    {
        // GIVEN
        $make = fn(int $number): \Closure => fn(Connection $other) => self::repository($other)->save($this->type('unit'), DataObject::create(new ObjectId(self::id($number)), ObjectContentParser::parse($this->type('unit')->definition->fields, '{}'), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable())));

        // WHEN
        $status = $this->meet(['/writes', self::writes(self::put('unit', 2, 5), self::put('unit', 1, 5)), 'POST'], $make(1), $make(2));

        // THEN
        self::assertSame(200, $status);
        self::assertSame(['{"number":5}', '{"number":5}'], [$this->contentOf('unit', 1), $this->contentOf('unit', 2)]);
    }

    public function testAReaderOfTheChangesMissesNoneOfSeveralTypes(): void
    {
        // GIVEN
        $types = [$this->type('unit'), $this->type('note')];
        $seen = [[], []];
        $read = function () use ($types, &$seen): void {
            foreach ($types as $index => $type) {
                $last = array_last($seen[$index]);
                array_push($seen[$index], ...array_map(static fn(ObjectChange $change): int => $change->number->value, iterator_to_array(new DbalChangeReader($this->connection)->list($type, new PageSize(100), $last === null ? null : new ChangeNumber($last)), false)));
            }
        };
        $this->server = new RunningServer();
        $statuses = [];

        // WHEN
        foreach (range(1, 8) as $round) {
            $writes = array_map(static function (int $number) use ($round): array {
                $puts = [self::put('unit', $number, $round), self::put('note', $number, $round), self::put('unit', 50 + $number, $round)];

                return ['/writes', self::writes(...($number % 2 === 0 ? $puts : array_reverse($puts))), 'POST'];
            }, range(1, 8));
            $writes[] = ['/objects/unit/' . self::id(99), \sprintf('{"number": %d}', $round)];
            array_push($statuses, ...$this->server->writeAtOnce($writes, $read));
        }

        $read();
        $read();

        // THEN
        self::assertSame([200 => 64, 201 => 1, 204 => 7], array_count_values($statuses));
        self::assertSame([range(1, 136), range(1, 64)], $seen);
    }

    public function testAWorkerWritesAsMuchAsARequestCanHaveAndKeepsNothing(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $worker = $this->server->workers();
        $content = static fn(int $number, int $round): string => \sprintf('{"number": %d, "tags": [%s]}', $round, implode(',', array_fill(0, 92, $number)));
        $largest = static fn(int $round): string => str_pad(self::writes(...array_map(static fn(int $number): string => \sprintf('{"put": {"type": "contract", "id": "%s", "content": %s}}', self::id($number), $content($number, $round)), range(1, 1000))), WriteObjectsRequestResolver::MAX_BYTES);

        // WHEN
        $first = $this->server->answer('POST', '/writes', $largest(1))[0];
        $second = $this->server->answer('POST', '/writes', $largest(2))[0];
        $deleted = $this->server->answer('POST', '/writes', self::writes(...array_map(static fn(int $number): string => self::gone('contract', $number), range(1, 1000))))[0];
        $small = $this->server->answer('POST', '/writes', self::writes(self::put('unit', 1, 1)));

        // THEN
        self::assertSame([200, 200, 200], [$first, $second, $deleted]);
        self::assertSame([200, \sprintf('{"writes":[{"type":"unit","id":"%s","revision":1}]}', self::id(1))], $small);
        self::assertSame($worker, $this->server->workers());
    }

    /**
     * Somebody else does the first step before the request, and the second one while the request waits for the first. The
     * database must not find that they wait for each other.
     *
     * @param array{string, string, non-empty-string} $request an address, a body and a method
     * @param callable(Connection): mixed $first
     * @param callable(Connection): mixed $then
     *
     * @return int the status
     */
    private function meet(array $request, callable $first, callable $then): int
    {
        $this->server = new RunningServer('http.pool.num_workers=1');
        $before = $this->deadlocks();
        $other = $this->otherConnection();
        $other->beginTransaction();

        if ($other->getDatabasePlatform() instanceof SQLitePlatform) {
            // Its only lock, which every write takes at once.
            $other->executeStatement('UPDATE types SET id = id WHERE 1 = 0');
        }

        $first($other);
        $start = microtime(true);
        $statuses = $this->server->writeAtOnce([$request], static function () use ($other, $start, $then): void {
            if ($other->isTransactionActive() && microtime(true) - $start > 0.5) {
                $then($other);
                $other->commit();
            }
        });
        $other->close();
        self::assertSame($before, $this->deadlocks());

        return $statuses[0];
    }

    /** @return list<string> the number, the operation and the object of each */
    private function changes(string $type): array
    {
        return array_map(
            static fn(ObjectChange $change): string => \sprintf('%d %s %d', $change->number->value, $change->operation->value, (int) substr($change->id->value, -12)),
            iterator_to_array(new DbalChangeReader($this->connection)->list($this->type($type), new PageSize(100), null), false),
        );
    }

    /** @param \Closure(): void $then called when everything is saved, before it is committed */
    private function interrupted(\Closure $then): ObjectRepository
    {
        return new readonly class (self::repository($this->connection), $then) implements ObjectRepository {
            public function __construct(private ObjectRepository $objects, private \Closure $then) {}

            public function find(Type $type, ObjectId $id): ?DataObject
            {
                return $this->objects->find($type, $id);
            }

            public function lock(Type $type, ObjectIds $ids, bool $toDelete): void
            {
                $this->objects->lock($type, $ids, $toDelete);
            }

            public function save(Type $type, DataObject $object): void
            {
                $this->objects->save($type, $object);
            }

            public function saveAll(ChangedObjects $objects): int
            {
                $changed = $this->objects->saveAll($objects);
                ($this->then)();

                return $changed;
            }
        };
    }

    /**
     * @param list<string> $types
     * @param list<int> $numbers
     */
    private static function all(array $types, array $numbers, int $value): string
    {
        $puts = [];

        foreach ($types as $type) {
            foreach ($numbers as $number) {
                $puts[] = self::put($type, $number, $value, $type === 'unit' ? null : 1 + $number % 20);
            }
        }

        return self::writes(...$puts);
    }

    private static function writes(string ...$writes): string
    {
        return '{"writes": [' . implode(', ', $writes) . ']}';
    }

    private static function put(string $type, int $number, int $value, ?int $unit = null): string
    {
        return \sprintf('{"put": {"type": "%s", "id": "%s", "content": {"number": %d%s}}}', $type, self::id($number), $value, $unit === null ? '' : \sprintf(', "unit": "%s"', self::id($unit)));
    }

    private static function gone(string $type, int $number): string
    {
        return \sprintf('{"delete": {"type": "%s", "id": "%s"}}', $type, self::id($number));
    }
}
