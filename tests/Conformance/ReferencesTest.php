<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Filter\FilterParser;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectSort;
use App\Application\Objects\Port\ReferenceTargets;
use App\Application\PageSize;
use App\Application\Types\DefineType;
use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\ReferencedTypes;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalDefinitionLock;
use App\Infrastructure\Persistence\DbalReferenceTargets;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalTypeTables;
use App\Tests\Application\Types\Fake\RememberedChanges;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Symfony\Component\Clock\MockClock;

final class ReferencesTest extends ObjectsConformanceTestCase
{
    private Type $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->define('customer', [['name' => 'name', 'kind' => 'text']]);
        $this->define('product', [['name' => 'name', 'kind' => 'text']]);
        $this->order = $this->define('order', [
            ['name' => 'customer', 'kind' => 'reference', 'to' => 'customer'],
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [
                ['name' => 'product', 'kind' => 'reference', 'to' => 'product', 'classification' => 'public', 'description' => 'A field.'],
                ['name' => 'quantity', 'kind' => 'integer', 'classification' => 'public', 'description' => 'A field.'],
            ]]],
            ['name' => 'related', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'order']],
        ], versioned: true);

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'customer', $number, '{"name": "x"}');
            $this->write($this->connection, 'product', $number, '{"name": "x"}');
        }
    }

    public function testAReferenceIsKeptReadFilteredAndSortedBy(): void
    {
        // GIVEN
        $this->write($this->connection, 'order', 11, self::json(customer: 2, products: [1, 3]));
        $this->write($this->connection, 'order', 12, self::json(customer: 1, products: [2], related: [11, 12]));
        $this->write($this->connection, 'order', 13, '{}');

        // THEN
        self::assertJsonStringEqualsJsonString(
            self::json(customer: 1, products: [2], related: [11, 12]),
            self::reader($this->connection)->read(ObjectQuery::one(VisibleType::everything($this->order), new ObjectId(self::id(12))))->last()?->content->toJson() ?? '',
        );
        self::assertSame([11], $this->found(\sprintf("customer == '%s'", self::id(2))));
        self::assertSame([12, 13], $this->found(\sprintf("customer != '/objects/customer/%s'", self::id(2))));
        self::assertSame([13], $this->found('customer == null'));
        self::assertSame([11], $this->found(\sprintf("items.product == '%s'", self::id(3))));
        self::assertSame([12], $this->found(\sprintf("related == '%s'", self::id(11))));
        self::assertSame([12, 11, 13], $this->found('', 'customer'));
    }

    public function testATargetThatIsNotThereIsNamedAndNothingIsWritten(): void
    {
        // GIVEN
        $this->markDeleted('customer', 3);

        try {
            // WHEN
            $this->write($this->connection, 'order', 11, self::json(customer: 3, products: [1, 9, 2, 8], related: [11, 12]));
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertSame(['/customer', '/related/1', '/items/1/product', '/items/3/product'], self::pointers($refusal->findings));
            self::assertCount(0, $this->found(''));
        }
    }

    public function testAThousandTargetsAreFound(): void
    {
        // GIVEN
        for ($number = 100; $number < 1100; ++$number) {
            $this->connection->insert('data_product_objects', ['id' => self::id($number), 'rev' => 1, 'created_at' => '2026-12-30 12:00:00', 'created_by' => 'x', 'updated_at' => '2026-12-30 12:00:00', 'updated_by' => 'x']);
        }

        // THEN
        self::assertTrue($this->write($this->connection, 'order', 11, self::json(products: range(1099, 100))));
    }

    public function testManyTargetsAreLookedForInParts(): void
    {
        // GIVEN
        $wanted = array_map(static fn(int $number): ObjectId => new ObjectId(self::id($number)), [...range(1, 3), ...range(1001, 11_000)]);
        $this->write($this->connection, 'product', 11_000, '{"name": "x"}');

        // WHEN
        $there = new DbalReferenceTargets($this->connection)->hold(new TypeName('product'), new ObjectIds(...$wanted));

        // THEN
        self::assertSame([1, 2, 3, 11_000], array_map(static fn(ObjectId $id): int => (int) substr($id->value, -12), iterator_to_array($there)));
    }

    public function testAWriteThatChangesNothingDoesNotNeedItsTargets(): void
    {
        // GIVEN
        $this->write($this->connection, 'order', 11, self::json(customer: 1));
        $this->markDeleted('customer', 1);

        // THEN
        self::assertFalse($this->write($this->connection, 'order', 11, self::json(customer: 1)));
        self::assertSame(1, $this->restore('order', 11, 1, 'anna', '13:00:00'));
    }

    public function testARevisionThatPointsAtNothingIsNotRestored(): void
    {
        // GIVEN
        $this->write($this->connection, 'order', 11, self::json(customer: 1));
        $this->write($this->connection, 'order', 11, self::json(customer: 2));
        $this->write($this->connection, 'order', 11, '{}');
        $this->markDeleted('customer', 1);

        try {
            // WHEN
            $this->restore('order', 11, 1, 'anna', '13:00:00');
            self::fail('The revision was restored.');
        } catch (RevisionNotRestorable $refusal) {
            // THEN
            self::assertSame(['/customer'], self::pointers($refusal->findings));
            self::assertStringContainsString('write it as the content of the object', $refusal->getMessage());
        }

        self::assertSame(4, $this->restore('order', 11, 2, 'anna', '13:00:00'));
    }

    public function testOfADeletedObjectItIsSaidHowToWriteIt(): void
    {
        // GIVEN
        $this->write($this->connection, 'order', 11, self::json(customer: 1));
        $this->delete($this->connection, 'order', 11);
        $this->markDeleted('customer', 1);

        // THEN
        $this->expectExceptionObject(new \RuntimeException('Revision 1 cannot be restored: its content cannot be written as it is. Read it, change what is named here, and write it as the content of the object with "restore=true", because the object is deleted.'));

        // WHEN
        $this->restore('order', 11, 1, 'anna', '13:00:00');
    }

    public function testATargetCannotBeDeletedWhileItIsPointedAt(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $refused = false;
        $targets = new class (new DbalReferenceTargets($this->connection), function () use ($other, &$refused): void {
            try {
                $this->lockForDeletion($other, 1);
            } catch (DriverException) {
                $refused = true;
            }
        }) implements ReferenceTargets {
            public function __construct(private readonly ReferenceTargets $targets, private readonly \Closure $then) {}

            public function there(TypeName $type, ObjectIds $ids): ObjectIds
            {
                return $this->targets->there($type, $ids);
            }

            public function hold(TypeName $type, ObjectIds $ids): ObjectIds
            {
                $there = $this->targets->hold($type, $ids);
                ($this->then)();

                return $there;
            }
        };

        // WHEN
        $this->write($this->connection, 'order', 11, self::json(customer: 1), targets: $targets);

        // THEN
        self::assertTrue($refused);
        $this->lockForDeletion($other, 1);
        $other->close();
    }

    public function testATargetThatIsBeingDeletedIsWaitedFor(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $other->beginTransaction();
        $this->lockForDeletion($other, 1);

        try {
            // THEN
            $this->expectException(WriteInterrupted::class);

            // WHEN
            $this->write($this->connection, 'order', 11, self::json(customer: 1));
        } finally {
            $other->close();
        }
    }

    public function testATypeIsNotDefinedWhileATargetIsHeldForLong(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->executeStatement("UPDATE types SET active_minor = active_minor WHERE name = 'customer'");
        $definition = new TypeDefinitionParser()->parse('{"name": "visit", "description": "A type.", "fields": [{"name": "customer", "kind": "reference", "to": "customer", "classification": "public", "description": "A field."}]}');
        $types = new DbalTypeRepository($this->connection, new TypeDefinitionParser());
        $tables = new DbalTypeTables($this->connection);
        $define = new DefineType(new DbalDefinitionLock($this->connection, 1), $types, $tables, new ReferencedTypes($types, new DbalReferrerReader($this->connection, $types)), new MockClock(), new RememberedChanges());

        // WHEN
        try {
            $define($definition);
            $defined = true;
        } catch (DefinitionLockTaken) {
            $defined = false;
        }

        $other->rollBack();
        $define($definition);
        $tables->drop($definition->name, new MajorVersion(1));
        $this->differences = ['Missing table data_visit_objects', 'Missing table data_visit_changes', 'Missing table data_visit_deletions', 'Missing table data_visit_v1'];

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, $defined);
    }

    public function testOnlyPostgresqlPointsAtAnObjectThatIsBeingWritten(): void
    {
        // GIVEN
        $other = $this->otherConnection();
        $pointed = false;

        // WHEN
        $this->write($this->connection, 'customer', 1, '{"name": "y"}', meanwhile: function () use ($other, &$pointed): void {
            try {
                $pointed = $this->write($other, 'order', 11, self::json(customer: 1));
            } catch (WriteInterrupted) {
            }
        });

        // THEN
        self::assertSame($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, $pointed);
        $other->close();
    }

    private function lockForDeletion(Connection $connection, int $customer): void
    {
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA busy_timeout = 0');
            $connection->executeStatement('UPDATE data_customer_objects SET rev = rev WHERE id = ?', [self::id($customer)]);
        } else {
            $connection->fetchOne('SELECT id FROM data_customer_objects WHERE id = ? FOR UPDATE NOWAIT', [self::id($customer)]);
        }
    }

    private function markDeleted(string $type, int $number): void
    {
        $this->connection->update('data_' . $type . '_objects', ['deleted' => true], ['id' => self::id($number)], ['deleted' => 'boolean']);
    }

    /** @return list<int> */
    private function found(string $filter, string $sort = ''): array
    {
        $fields = $this->order->definition->fields;
        $sorted = LocatedField::find($fields, $sort);
        $query = ObjectQuery::page(VisibleType::everything($this->order), $fields, $filter === '' ? null : FilterParser::parse($filter, $fields), new ObjectSort($sorted instanceof LocatedField ? $sorted : null), new PageSize(100), null);
        $numbers = [];

        foreach (self::reader($this->connection)->read($query) as $object) {
            $numbers[] = (int) substr($object->id->value, -12);
        }

        return $numbers;
    }

    /**
     * @param array<int> $products
     * @param list<int> $related
     */
    private static function json(?int $customer = null, array $products = [], array $related = []): string
    {
        return json_encode(array_filter([
            'customer' => $customer === null ? null : self::id($customer),
            'items' => array_map(static fn(int $product): array => ['product' => self::id($product)], $products),
            'related' => array_map(self::id(...), $related),
        ], static fn(mixed $value): bool => $value !== null && $value !== []), \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function pointers(ErrorReport $findings): array
    {
        return array_map(static fn(MappingError $finding): string => $finding->pointer->toString(), $findings->errors);
    }
}
