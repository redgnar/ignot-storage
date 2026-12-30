<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalTypeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class DeletionRulesTest extends ObjectsConformanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->define('customer', [['name' => 'name', 'kind' => 'text']], versioned: true, erasable: true);
        $this->define('address', [self::reference('owner', 'customer', 'cascade'), ['name' => 'city', 'kind' => 'text']], versioned: true, erasable: true);
        $this->define('note', [self::reference('address', 'address', 'cascade')], versioned: true, erasable: true);
        $this->define('order', [
            self::reference('payer', 'customer', 'clear'),
            self::reference('seller', 'customer', 'refuse'),
            ['name' => 'delivery', 'kind' => 'structure', 'fields' => [self::reference('to', 'address', 'clear')]],
            ['name' => 'others', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'customer', 'on_delete' => 'clear']],
        ], versioned: true, audited: true);
        $this->write($this->connection, 'customer', 1, '{"name":"Anna"}');
        $this->write($this->connection, 'customer', 2, '{"name":"Ewa"}');
    }

    public function testADeletionGoesAsFarAsTheRulesSay(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1","city":"Lublin"}'));
        $this->write($this->connection, 'address', 12, self::json('{"owner":"2"}'));
        $this->write($this->connection, 'note', 21, self::json('{"address":"11"}'));
        $this->write($this->connection, 'note', 22, self::json('{"address":"12"}'));
        $this->write($this->connection, 'order', 31, self::json('{"payer":"1","seller":"2","delivery":{"to":"11"},"others":["1","2","1"]}'));
        $this->write($this->connection, 'order', 32, self::json('{"payer":"2","delivery":{"to":"12"},"others":["2"]}'));

        // WHEN
        self::assertSame(2, $this->delete($this->connection, 'customer', 1));

        // THEN
        self::assertSame(['address' => [12], 'customer' => [2], 'note' => [22], 'order' => [31, 32]], $this->there());
        self::assertSame(self::json('{"seller":"2","others":["2"]}'), $this->content('order', 31));
        self::assertSame(['1 2 delete'], $this->changes('customer', 2));
        self::assertSame(['11 2 delete'], $this->changes('address', 2));
        self::assertSame(['21 2 delete'], $this->changes('note', 2));
        self::assertSame(['31 2 update'], $this->changes('order', 2));
        self::assertSame(['jan', '["others","payer","delivery"]'], $this->connection->fetchNumeric('SELECT created_by, fields FROM data_order_changes WHERE seq = 3'));
        self::assertEquals(2, $this->connection->fetchOne('SELECT COUNT(*) FROM data_order_revisions WHERE object_id = ?', [self::id(31)]));

        // WHEN
        $this->restore('customer', 1, 1, 'anna', '15:00:00');

        // THEN
        self::assertSame(['address' => [12], 'customer' => [1, 2], 'note' => [22], 'order' => [31, 32]], $this->there());
        self::assertSame(3, $this->restore('address', 11, 1, 'anna', '15:00:00'));
        self::assertSame(3, $this->delete($this->connection, 'customer', 1, erase: true) - 1);
        self::assertSame(['address' => [12], 'customer' => [2], 'note' => [22], 'order' => [31, 32]], $this->there());
    }

    public function testErasingReachesWhatWasDeletedBefore(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $this->write($this->connection, 'address', 12, self::json('{"owner":"2"}'));
        $this->write($this->connection, 'note', 21, self::json('{"address":"11"}'));
        $this->write($this->connection, 'note', 22, self::json('{"address":"11"}'));
        $this->delete($this->connection, 'note', 21);
        $this->delete($this->connection, 'customer', 1);

        // WHEN
        $this->delete($this->connection, 'customer', 1, erase: true);

        // THEN
        foreach (['customer' => [2], 'address' => [12], 'note' => []] as $type => $left) {
            self::assertSame($left, $this->numbers(\sprintf('SELECT DISTINCT object_id FROM data_%s_revisions WHERE content IS NOT NULL ORDER BY object_id', $type)));
        }
    }

    public function testOneThatHasToStayKeepsEverything(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $this->write($this->connection, 'order', 31, self::json('{"payer":"1"}'));
        $this->write($this->connection, 'order', 32, self::json('{"seller":"1"}'));

        // WHEN
        try {
            $this->delete($this->connection, 'customer', 1);
            self::fail('The object was deleted.');
        } catch (ObjectReferenced) {
        }

        // THEN
        self::assertSame(['address' => [11], 'customer' => [1, 2], 'note' => [], 'order' => [31, 32]], $this->there());
        self::assertSame(self::json('{"payer":"1"}'), $this->content('order', 31));
    }

    public function testWhatGotAnotherOwnerMeanwhileStays(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $objects = $this->interrupted('address', fn(Connection $other): bool => $this->write($other, 'address', 11, self::json('{"owner":"2"}')));

        // WHEN
        $this->delete($this->connection, 'customer', 1, objects: $objects);

        // THEN
        self::assertSame(['address' => [11], 'customer' => [2], 'note' => [], 'order' => []], $this->there());
    }

    public function testATypeWhoseDefinitionWasInterruptedPointsAtNothing(): void
    {
        // GIVEN
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $definition = new TypeDefinitionParser()->parse(json_encode(['name' => 'visit', 'description' => 'A type.', 'fields' => [self::reference('customer', 'customer', 'refuse')]], \JSON_THROW_ON_ERROR));
        // It has no tables yet.
        $types->save(Type::define($types->nextId(), $definition, new \DateTimeImmutable()));

        // THEN
        self::assertSame(2, $this->delete($this->connection, 'customer', 1));
    }

    public function testWhatWasDeletedWithAnotherOwnerMeanwhileIsNotErased(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $objects = $this->interrupted('address', function (Connection $other): bool {
            $this->write($other, 'address', 11, self::json('{"owner":"2"}'));

            return $this->delete($other, 'address', 11) > 0;
        });

        // WHEN
        $this->delete($this->connection, 'customer', 1, erase: true, objects: $objects);

        // THEN
        self::assertSame(4, $this->restore('address', 11, 2, 'anna', '15:00:00'));
        self::assertSame(self::json('{"owner":"2"}'), $this->content('address', 11));
    }

    public function testWhatPointsSomewhereElseMeanwhileIsNotChanged(): void
    {
        // GIVEN
        $this->write($this->connection, 'order', 31, self::json('{"payer":"1"}'));
        $objects = $this->interrupted('order', fn(Connection $other): bool => $this->write($other, 'order', 31, self::json('{"payer":"2"}')));

        // WHEN
        $this->delete($this->connection, 'customer', 1, objects: $objects);

        // THEN
        self::assertSame(self::json('{"payer":"2"}'), $this->content('order', 31));
        self::assertSame(['31 1 create', '31 2 update'], $this->changes('order', 0));
    }

    public function testWhatStartsToPointAtADependentMeanwhileCounts(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $objects = $this->interrupted('address', fn(Connection $other): bool => $this->write($other, 'order', 31, self::json('{"delivery":{"to":"11"},"seller":"2"}')));

        // WHEN
        $this->delete($this->connection, 'customer', 1, objects: $objects);

        // THEN
        self::assertSame(self::json('{"seller":"2"}'), $this->content('order', 31));
    }

    public function testNothingStartsToPointAtADependentOnceItIsLocked(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $refused = false;
        $objects = $this->interrupted('address', function () use (&$refused): bool {
            try {
                return $this->write($this->otherConnection(), 'order', 31, self::json('{"delivery":{"to":"11"}}'));
            } catch (WriteInterrupted) {
                return $refused = true;
            }
        }, locked: true);

        // WHEN
        $this->delete($this->connection, 'customer', 1, objects: $objects);

        // THEN
        self::assertTrue($refused);
        self::assertSame(['address' => [], 'customer' => [2], 'note' => [], 'order' => []], $this->there());
    }

    public function testADependentGoesWithTheOwnerItHasNow(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $this->write($this->connection, 'address', 11, self::json('{"owner":"2"}'));

        // WHEN
        $this->delete($this->connection, 'customer', 2);

        // THEN
        self::assertSame(['address' => [], 'customer' => [1], 'note' => [], 'order' => []], $this->there());
    }

    public function testARestoredDependentGoesWithTheOwnerItGotBack(): void
    {
        // GIVEN
        $this->write($this->connection, 'address', 11, self::json('{"owner":"1"}'));
        $this->write($this->connection, 'address', 11, self::json('{"owner":"2"}'));
        $this->delete($this->connection, 'address', 11);
        $this->restore('address', 11, 1, 'anna', '15:00:00');

        // WHEN
        $this->delete($this->connection, 'customer', 1);

        // THEN
        self::assertSame(['address' => [], 'customer' => [2], 'note' => [], 'order' => []], $this->there());
    }

    /**
     * @param \Closure(Connection): bool $happens
     * @param bool $locked whether it happens just after the objects of the type are locked, or just before
     */
    private function interrupted(string $type, \Closure $happens, bool $locked = false): ObjectRepository
    {
        // SQLite would let nobody else write.
        $other = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $this->connection : $this->otherConnection();

        return new class (self::repository($this->connection), $type, static fn(): bool => $happens($other), $locked) implements ObjectRepository {
            /** @param (\Closure(): bool)|null $happens */
            public function __construct(private readonly ObjectRepository $objects, private readonly string $type, private ?\Closure $happens, private readonly bool $locked) {}

            public function find(Type $type, ObjectId $id): ?DataObject
            {
                if ($this->locked) {
                    $this->interrupt($type);
                }

                return $this->objects->find($type, $id);
            }

            public function lock(Type $type, ObjectIds $ids, bool $toDelete): void
            {
                if (!$this->locked) {
                    $this->interrupt($type);
                }

                $this->objects->lock($type, $ids, $toDelete);
            }

            public function save(Type $type, DataObject $object): void
            {
                $this->objects->save($type, $object);
            }

            private function interrupt(Type $type): void
            {
                if ($type->definition->name->value === $this->type && $this->happens !== null) {
                    $happens = $this->happens;
                    $this->happens = null;
                    $happens();
                }
            }
        };
    }

    /** @return array<string, mixed> */
    private static function reference(string $name, string $to, string $rule): array
    {
        return ['name' => $name, 'kind' => 'reference', 'to' => $to, 'on_delete' => $rule, 'required' => $rule === 'cascade', 'classification' => 'public', 'description' => 'A field.'];
    }

    /** @param string $json with a number in quotes for each id */
    private static function json(string $json): string
    {
        return (string) preg_replace_callback('~"(\d+)"~', static fn(array $match): string => '"' . self::id((int) $match[1]) . '"', $json);
    }

    private function content(string $type, int $number): ?string
    {
        $defined = new DbalTypeRepository($this->connection, new TypeDefinitionParser())->find(new TypeName($type)) ?? self::fail('The type is not there.');

        return self::repository($this->connection)->find($defined, new ObjectId(self::id($number)))?->content?->toJson();
    }

    /** @return array<string, list<int>> the numbers of the objects with content */
    private function there(): array
    {
        $there = [];

        foreach (['address', 'customer', 'note', 'order'] as $type) {
            $there[$type] = $this->numbers(\sprintf('SELECT id FROM data_%s_v1 ORDER BY id', $type));
            self::assertSame($there[$type], $this->numbers(\sprintf('SELECT id FROM data_%s_objects WHERE NOT deleted ORDER BY id', $type)));
        }

        return $there;
    }

    /** @return list<int> */
    private function numbers(string $sql): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn($sql);

        return array_map(static fn(string $id): int => (int) substr($id, -12), $ids);
    }

    /** @return list<string> those after the first ones, each an object, a revision and an operation */
    private function changes(string $type, int $from): array
    {
        /** @var list<array{object_id: string, rev: int|numeric-string, operation: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT object_id, rev, operation FROM data_%s_changes WHERE seq > ? ORDER BY seq', $type), [$from]);

        return array_map(static fn(array $row): string => \sprintf('%d %d %s', (int) substr($row['object_id'], -12), $row['rev'], $row['operation']), $rows);
    }
}
