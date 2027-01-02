<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\WritesRefused;
use App\Application\Objects\WriteFinding;
use App\Application\Objects\WrittenObject;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\UniqueFields;
use App\Infrastructure\Persistence\DbalValueHolders;
use App\Infrastructure\Persistence\TypeTableNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** Several objects in one request, of which some want what others have. */
final class WriteUniqueValuesTest extends ObjectsConformanceTestCase
{
    private ?RunningServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $unit = static fn(string $rule): array => ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit', 'on_delete' => $rule, 'filterable' => true, 'required' => $rule === 'cascade'];
        $this->define('unit', [['name' => 'number', 'kind' => 'integer']]);
        $this->define('contract', [['name' => 'number', 'kind' => 'text', 'max_length' => 40, 'filterable' => true], ['name' => 'year', 'kind' => 'integer', 'filterable' => true], $unit('cascade')], versioned: true, unique: [['number'], ['unit', 'year']]);
        $this->define('note', [['name' => 'number', 'kind' => 'text', 'max_length' => 40, 'filterable' => true], $unit('clear')], unique: [['number']]);
        $this->send(self::put('unit', 1, '{}'), self::put('unit', 2, '{}'));
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    public function testWhatIsGivenUpIsFreeForTheWritesAfterIt(): void
    {
        // GIVEN
        $this->send(self::contract(1, 'A', year: 2026), self::contract(2, 'B'), self::contract(3, 'C', 2), self::contract(4, 'D', 2, 2000), self::note(1, 'N'));

        // WHEN
        $written = $this->send(
            self::contract(2, 'A2', year: 2025),
            self::contract(1, 'B', year: 2027),
            self::contract(5, 'A', year: 2026),
            self::gone('unit', 2),
            self::contract(6, 'C'),
            self::contract(7, 'D'),
            self::gone('note', 1),
            self::note(2, 'N'),
        );

        // THEN
        self::assertSame(['contract 2', 'contract 2', 'contract 1', 'unit 2', 'contract 1', 'contract 1', 'note 2', 'note 1'], $written);
        self::assertSame([null, null], [$this->contentOf('contract', 3), $this->contentOf('contract', 4)]);
        self::assertSame(\sprintf('{"number":"B","year":2027,"unit":"%s"}', self::id(1)), $this->contentOf('contract', 1));
    }

    public function testEveryValueThatCannotBeHadIsNamedWithWhoHasIt(): void
    {
        // GIVEN
        $this->send(self::contract(1, 'A', year: 2026), self::contract(2, 'B'), self::contract(3, 'C', 2), self::note(1, 'N'));

        // WHEN
        $refusal = $this->refusal(
            self::contract(4, 'A', year: 2026),
            self::contract(5, 'C'),
            self::note(2, 'N'),
            self::contract(6, 'B'),
            self::contract(2, 'B2'),
            self::gone('unit', 2),
        );

        // THEN
        self::assertSame([
            '/writes/0/put/content/number 1',
            '/writes/0/put/content/unit 1',
            '/writes/1/put/content/number 3 later',
            '/writes/2/put/content/number 1',
            '/writes/3/put/content/number 2 later',
        ], self::named($refusal));
        self::assertTrue($refusal->isOfTheStore());
        self::assertSame([null, null], [$this->contentOf('contract', 4), $this->contentOf('note', 2)]);
    }

    public function testTwoOfThemCannotHaveTheSameValue(): void
    {
        // GIVEN
        $this->send(self::contract(1, 'A'), self::contract(2, 'B'));

        // WHEN
        $new = $this->refusal(self::contract(3, 'C'), self::contract(4, 'C'), self::contract(5, 'C'));
        $takenOver = $this->refusal(self::contract(1, 'A2'), self::contract(3, 'A'), self::contract(4, 'A'));
        $kept = $this->refusal(self::contract(3, 'B'), self::contract(2, 'B', year: 1));

        // THEN
        self::assertSame([
            ['/writes/1/put/content/number 3 too', '/writes/2/put/content/number 3 too'],
            ['/writes/2/put/content/number 3 too'],
            ['/writes/0/put/content/number 2 too'],
        ], [self::named($new), self::named($takenOver), self::named($kept)]);
        self::assertSame([false, false, false], [$new->isOfTheStore(), $takenOver->isOfTheStore(), $kept->isOfTheStore()]);
    }

    public function testSendingThemAgainChangesNothing(): void
    {
        // GIVEN
        $this->send(self::contract(1, 'A'), self::contract(2, 'B'));
        $writes = [self::contract(1, 'C'), self::contract(2, 'A')];

        // WHEN
        $written = [$this->send(...$writes), $this->send(...$writes)];

        // THEN
        self::assertSame([['contract 2', 'contract 2'], ['contract 2', 'contract 2']], $written);
    }

    /** As long as a change of the type is not finished, an index can refuse what the definition allows. */
    public function testAnIndexTheDefinitionDoesNotKnowIsAnsweredHonestly(): void
    {
        // GIVEN
        $fields = new UniqueFields(new FieldName('number'));
        $this->define('label', [['name' => 'number', 'kind' => 'integer', 'filterable' => true]]);
        $this->connection->executeStatement(\sprintf('CREATE UNIQUE INDEX %s ON data_label_v1 (number)', TypeTableNames::unique('data_label_v1', $fields)));
        $this->differences = ['Left index ' . TypeTableNames::unique('data_label_v1', $fields) . ' of data_label_v1 (number)'];
        $label = static fn(int $number, int $value): string => self::put('label', $number, \sprintf('{"number":%d}', $value));
        $this->send($label(1, 1), $label(2, 2));

        // WHEN
        $handedOver = $this->send($label(1, 3), $label(3, 1));
        $refusal = $this->refusal($label(4, 2), $label(5, 5), $label(6, 5));

        // THEN
        self::assertSame(['label 2', 'label 1'], $handedOver);
        self::assertSame(['/writes/0/put/content/number 2', '/writes/2/put/content/number 5 too'], self::named($refusal));

        foreach ($refusal->findings as $finding) {
            self::assertStringContainsString('because of a change of the type that is not finished', $finding->message);
        }
    }

    /** MariaDB does not list a table at the moment an ALTER TABLE ends. */
    public function testNobodyChangesATableWhoseIndexesAWriteHasLookedAt(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $isMariaDb = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $contract = $this->type('contract');

        // WHEN
        $isChanged = $this->connection->transactional(function () use ($other, $isMariaDb, $contract): bool {
            self::assertCount(2, new DbalValueHolders($this->connection)->checks($contract));

            if (!$isMariaDb) {
                return false;
            }

            try {
                $other->executeStatement('SET lock_wait_timeout = 1');
                $other->executeStatement('ALTER TABLE data_contract_v1 ADD COLUMN new INTEGER');

                return true;
            } catch (LockWaitTimeoutException) {
                return false;
            }
        });

        // THEN
        self::assertFalse($isChanged);
    }

    public function testAValueThatIsTakenMeanwhileIsNamedAtItsPlaceToo(): void
    {
        // GIVEN
        $this->send(self::contract(1, 'A'));

        // WHEN
        $refusal = $this->refusalOf(fn(): mixed => $this->writeTogether($this->connection, self::writes(self::note(1, 'N'), self::contract(2, 'A')), holders: self::nobody()));

        // THEN
        self::assertSame(['/writes/1/put/content/number 1'], self::named($refusal));
        self::assertNull($this->contentOf('note', 1));
    }

    /** Each has what the other one wants, and the database stops one of them. */
    public function testTwoThatTakeTheSameValuesInOppositeOrderAreBothAnswered(): void
    {
        // GIVEN
        $this->server = new RunningServer('http.pool.num_workers=1');
        $before = $this->deadlocks();
        $other = $this->otherConnection();
        $other->beginTransaction();
        $this->insert($other, 11, 'B');
        $isKept = null;
        $start = microtime(true);

        // WHEN
        $status = $this->server->writeAtOnce([['/writes', self::writes(self::contract(1, 'A'), self::contract(2, 'B')), 'POST']], function () use ($other, $start, &$isKept): void {
            if ($isKept === null && microtime(true) - $start > 0.5) {
                try {
                    $this->insert($other, 12, 'A');
                    $other->commit();
                    $isKept = true;
                } catch (DeadlockException) {
                    $other->rollBack();
                    $isKept = false;
                }
            }
        })[0];

        // THEN
        $other->close();
        self::assertSame($isKept === true ? 409 : 200, $status);
        self::assertSame($isKept === true, $this->contentOf('contract', 1) === null);

        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::assertGreaterThan($before, $this->deadlocks());
        }
    }

    public function testOneOfManyThatTakeTheSameValuesGetsThem(): void
    {
        // GIVEN
        $this->server = new RunningServer();
        $statuses = [];

        // WHEN
        foreach (range(1, 25) as $round) {
            $values = array_map(static fn(int $number): string => $round . '-' . $number, range(1, 10));
            $writes = [];

            foreach ([$values, array_reverse($values)] as $place => $some) {
                $writes[] = ['/writes', self::writes(...array_map(static fn(int $number, string $value): string => self::contract(1000 * $round + 100 * $place + $number, $value), array_keys($some), $some)), 'POST'];
            }

            array_push($statuses, ...$this->server->writeAtOnce($writes, static function (): void {}));
        }

        // THEN
        self::assertEquals([200 => 25, 409 => 25], array_count_values($statuses));
    }

    private function insert(Connection $connection, int $number, string $value): void
    {
        $type = $this->type('contract');
        $content = ObjectContentParser::parse($type->definition->fields, \sprintf('{"number":"%s","unit":"%s"}', $value, self::id(1)));
        self::repository($connection)->save($type, DataObject::create(new ObjectId(self::id($number)), $content, new Authorship(new CallerIdentity('somebody'), new \DateTimeImmutable('2026-12-31'))));
    }

    /** @return list<string> the type and the revision of each */
    private function send(string ...$writes): array
    {
        return array_map(static fn(WrittenObject $one): string => $one->key->type->value . ' ' . $one->revision->value, iterator_to_array($this->writeTogether($this->connection, self::writes(...$writes)), false));
    }

    private function refusal(string ...$writes): WritesRefused
    {
        return $this->refusalOf(fn(): mixed => $this->writeTogether($this->connection, self::writes(...$writes)));
    }

    /** @param \Closure(): mixed $write */
    private function refusalOf(\Closure $write): WritesRefused
    {
        try {
            $write();
        } catch (WritesRefused $refusal) {
            return $refusal;
        }

        self::fail('They were written.');
    }

    /** @return list<string> the place, the holder, and what the request does with it */
    private static function named(WritesRefused $refusal): array
    {
        return array_map(static function (WriteFinding $one): string {
            self::assertSame('object.value_taken', $one->code);

            return $one->at->toString() . ' ' . (int) substr($one->holder->value ?? '', -12) . match (true) {
                str_ends_with($one->message, ' It gives that up later in this request.') => ' later',
                str_ends_with($one->message, ' Both are in this request.') => ' too',
                default => '',
            };
        }, iterator_to_array($refusal->findings, false));
    }

    private static function writes(string ...$writes): string
    {
        return '{"writes": [' . implode(', ', $writes) . ']}';
    }

    private static function put(string $type, int $number, string $content): string
    {
        return \sprintf('{"put": {"type": "%s", "id": "%s", "content": %s}}', $type, self::id($number), $content);
    }

    private static function gone(string $type, int $number): string
    {
        return \sprintf('{"delete": {"type": "%s", "id": "%s"}}', $type, self::id($number));
    }

    private static function contract(int $number, string $value, int $unit = 1, ?int $year = null): string
    {
        return self::put('contract', $number, \sprintf('{"number":"%s",%s"unit":"%s"}', $value, $year === null ? '' : \sprintf('"year":%d,', $year), self::id($unit)));
    }

    private static function note(int $number, string $value): string
    {
        return self::put('note', $number, \sprintf('{"number":"%s"}', $value));
    }
}
