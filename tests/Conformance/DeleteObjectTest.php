<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\DeleteObject;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ObjectPresence;
use App\Application\Objects\RevisionSummary;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalObjectRegistry;
use App\Infrastructure\Persistence\DbalReferrerReader;
use App\Infrastructure\Persistence\DbalRevisionReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\DbalWriteTransaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class DeleteObjectTest extends ObjectsConformanceTestCase
{
    private const string CONTENT = '{"name":"Anna","address":{"city":"Lublin"},"tags":["a","b"]}';

    private const array FIELDS = [
        ['name' => 'name', 'kind' => 'text'],
        ['name' => 'address', 'kind' => 'structure', 'fields' => [['name' => 'city', 'kind' => 'text', 'max_length' => 50, 'classification' => 'public', 'description' => 'A field.', 'filterable' => true]]],
        ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']],
    ];

    public function testADeletedObjectLeavesOnlyItsHistoryAndComesBackWhole(): void
    {
        // GIVEN
        $type = $this->define('customer', self::FIELDS, versioned: true, audited: true);
        $this->write($this->connection, 'customer', 1, self::CONTENT);
        $this->write($this->connection, 'customer', 2, self::CONTENT);

        // WHEN
        self::assertSame(2, $this->delete($this->connection, 'customer', 1));

        // THEN
        self::assertSame(['v1' => 1, 'v1_address' => 1, 'v1_tags' => 2], $this->rows());
        self::assertSame([ObjectPresence::Deleted, ObjectPresence::There, ObjectPresence::Never], array_map(
            fn(int $number): ObjectPresence => new DbalObjectRegistry($this->connection)->presence($type, new ObjectId(self::id($number))),
            [1, 2, 3],
        ));
        self::assertSame([[2, false], [1, true]], $this->revisions($type, 1));
        self::assertSame([['create', 1], ['create', 1], ['delete', 2]], $this->changes());

        // WHEN
        self::assertSame(3, $this->restore('customer', 1, 1, 'anna', '13:00:00'));

        // THEN
        self::assertSame(self::CONTENT, self::repository($this->connection)->find($type, new ObjectId(self::id(1)))?->content?->toJson());
        self::assertSame(['v1' => 2, 'v1_address' => 2, 'v1_tags' => 4], $this->rows());
        self::assertFalse($this->write($this->connection, 'customer', 1, '{}'));
    }

    public function testADeletedObjectIsNotWritten(): void
    {
        // GIVEN
        $this->define('customer', self::FIELDS);
        $this->write($this->connection, 'customer', 1, self::CONTENT);
        $this->delete($this->connection, 'customer', 1);

        // THEN
        $this->expectException(ObjectIsDeleted::class);

        // WHEN
        $this->write($this->connection, 'customer', 1, self::CONTENT);
    }

    public function testErasingLeavesNoContentAnywhere(): void
    {
        // GIVEN
        $type = $this->define('customer', self::FIELDS, versioned: true, erasable: true);

        foreach ([1, 2, 3] as $number) {
            $this->write($this->connection, 'customer', $number, self::CONTENT);
            $this->write($this->connection, 'customer', $number, '{"name": "Ewa"}');
        }

        $this->delete($this->connection, 'customer', 2);

        // WHEN
        $revisions = array_map(fn(int $number): int => $this->delete($this->connection, 'customer', $number, erase: true), [1, 2, 1, 2]);

        // THEN
        self::assertSame([3, 4, 3, 4], $revisions);
        self::assertSame([[3, false], [2, false], [1, false]], $this->revisions($type, 1));
        self::assertSame([[4, false], [3, false], [2, false], [1, false]], $this->revisions($type, 2));
        self::assertSame([[2, true], [1, true]], $this->revisions($type, 3));
        self::assertSame(['v1' => 1, 'v1_address' => 1, 'v1_tags' => 0], $this->rows());
        self::assertSame([['delete', 3], ['erase', 3], ['erase', 4]], \array_slice($this->changes(), 6));
    }

    public function testEveryFieldThatPointsAtAnObjectKeepsIt(): void
    {
        // GIVEN
        $reference = static fn(string $name): array => ['name' => $name, 'kind' => 'reference', 'to' => 'customer', 'classification' => 'public', 'description' => 'A field.'];
        $this->define('customer', [['name' => 'name', 'kind' => 'text'], $reference('parent')]);
        $this->define('order', [
            $reference('customer'),
            ['name' => 'delivery', 'kind' => 'structure', 'fields' => [$reference('to')]],
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$reference('for')]]],
            ['name' => 'others', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'customer']],
        ]);
        $this->write($this->connection, 'customer', 1, \sprintf('{"parent": "%s"}', self::id(1)));
        $this->write($this->connection, 'customer', 2, \sprintf('{"parent": "%s"}', self::id(1)));
        $documents = ['{"customer": "%1$s"}', '{"delivery": {"to": "%1$s"}}', '{"items": [{"for": "%1$s"}, {"for": "%1$s"}]}', '{"others": ["%1$s", "%1$s"]}'];

        foreach (range(11, 22) as $number) {
            $this->write($this->connection, 'order', $number, \sprintf($documents[0], self::id(1)));
        }

        foreach ($documents as $index => $document) {
            $this->write($this->connection, 'order', 31 + $index, \sprintf($document, self::id(1)));
        }

        // WHEN
        $found = [];

        try {
            $this->delete($this->connection, 'customer', 1);
            self::fail('The object was deleted.');
        } catch (ObjectReferenced $refusal) {
            foreach ($refusal->referrers as $referrers) {
                $found[$referrers->field->type->definition->name->value . ' ' . $referrers->field->field->path()] = array_map(static fn(ObjectId $id): int => (int) substr($id->value, -12), iterator_to_array($referrers->ids));
            }
        }

        // THEN
        self::assertSame(['customer parent' => [2], 'order customer' => range(11, 20), 'order delivery.to' => [32], 'order items.for' => [33], 'order others' => [34]], $found);

        foreach ([...range(11, 22), ...range(31, 34)] as $number) {
            $this->delete($this->connection, 'order', $number);
        }

        $this->write($this->connection, 'customer', 2, '{}');
        self::assertSame(2, $this->delete($this->connection, 'customer', 1));
    }

    public function testAReferenceWrittenBeforeTheObjectWasLockedCounts(): void
    {
        // GIVEN
        $this->define('customer', self::FIELDS);
        $this->define('order', [['name' => 'customer', 'kind' => 'reference', 'to' => 'customer']]);
        $this->write($this->connection, 'customer', 1, '{}');
        $objects = self::createStub(ObjectRepository::class);
        $objects->method('findToDelete')->willReturnCallback(function (Type $type, ObjectId $id): ?DataObject {
            // SQLite would let nobody else write.
            $other = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $this->connection : $this->otherConnection();
            $other->executeStatement('INSERT INTO data_order_objects (id, rev, created_at, created_by, updated_at, updated_by) VALUES (?, 1, ?, ?, ?, ?)', [self::id(11), '2026-12-30 12:00:00', 'x', '2026-12-30 12:00:00', 'x']);
            $other->executeStatement('INSERT INTO data_order_v1 (id, customer) VALUES (?, ?)', [self::id(11), $id->value]);

            return self::repository($this->connection)->findToDelete($type, $id);
        });

        // THEN
        $this->expectException(ObjectReferenced::class);

        // WHEN
        $this->delete($this->connection, 'customer', 1, objects: $objects);
    }

    public function testATypeCanPointAtOneThatIsBeingWritten(): void
    {
        // GIVEN
        $this->define('customer', self::FIELDS);
        $interrupted = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $type = Type::define(new TypeId(self::id(1)), new TypeDefinitionParser()->parse(json_encode(['name' => 'order', 'description' => 'An order.', 'fields' => [
            ['name' => 'customer', 'kind' => 'reference', 'to' => 'customer', 'classification' => 'public', 'description' => 'A field.'],
        ]], \JSON_THROW_ON_ERROR)), new \DateTimeImmutable());

        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $interrupted->afterTheFirst = function (): void {
                $this->write($this->connection, 'customer', 1, self::CONTENT);
            };
        }

        // WHEN
        new DbalTypeRepository($interrupted, new TypeDefinitionParser())->save($type);

        // THEN
        self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM type_references'));
        $interrupted->close();
        $this->connection->executeStatement('DELETE FROM type_references');
        $this->connection->executeStatement('DELETE FROM type_versions WHERE type_id = ?', [self::id(1)]);
        $this->connection->executeStatement('DELETE FROM types WHERE id = ?', [self::id(1)]);
    }

    public function testNobodyStartsToPointAtAnObjectThatIsBeingDeleted(): void
    {
        // GIVEN
        $this->define('customer', self::FIELDS);
        $this->define('order', [['name' => 'customer', 'kind' => 'reference', 'to' => 'customer']]);
        $this->write($this->connection, 'customer', 1, '{}');
        $other = $this->otherConnection();
        $write = fn(): bool => $this->write($other, 'order', 11, \sprintf('{"customer": "%s"}', self::id(1)));
        $refusals = [];

        // WHEN
        $this->delete($this->connection, 'customer', 1, meanwhile: static function () use ($write, &$refusals): void {
            try {
                $write();
            } catch (WriteInterrupted $refusal) {
                $refusals[] = $refusal::class;
            }
        });

        try {
            $write();
        } catch (ObjectNotValid $refusal) {
            $refusals[] = $refusal::class;
        }

        // THEN
        self::assertSame([WriteInterrupted::class, ObjectNotValid::class], $refusals);
        $other->close();
    }

    /** @param (callable(): void)|null $meanwhile what happens after the object was found */
    private function delete(Connection $connection, string $type, int $number, bool $erase = false, ?callable $meanwhile = null, ?ObjectRepository $objects = null): int
    {
        $types = new DbalTypeRepository($connection, new TypeDefinitionParser());

        return new DeleteObject(
            new GetType($types),
            new DbalWriteTransaction($connection, 1),
            $objects ?? self::repository($connection),
            new DbalReferrerReader($connection, $types),
            self::clock('14:00:00', $meanwhile),
        )(new TypeName($type), new ObjectId(self::id($number)), $erase, new CallerIdentity('jan'))->value;
    }

    /** @return array<string, int> how many rows the tables with the content have */
    private function rows(): array
    {
        $rows = [];

        foreach (['v1', 'v1_address', 'v1_tags'] as $table) {
            $count = $this->connection->fetchOne('SELECT COUNT(*) FROM data_customer_' . $table);
            self::assertIsNumeric($count);
            $rows[$table] = (int) $count;
        }

        return $rows;
    }

    /** @return list<array{int, bool}> each a number and whether it has content */
    private function revisions(Type $type, int $number): array
    {
        return array_map(
            static fn(RevisionSummary $summary): array => [$summary->number->value, $summary->hasContent],
            array_values(iterator_to_array(new DbalRevisionReader($this->connection)->list($type, new ObjectId(self::id($number)), new PageSize(100), null))),
        );
    }

    /** @return list<array{string, int}> each an operation and a revision */
    private function changes(): array
    {
        /** @var list<array{operation: string, rev: int|numeric-string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT operation, rev FROM data_customer_changes ORDER BY seq');

        return array_map(static fn(array $row): array => [$row['operation'], (int) $row['rev']], $rows);
    }
}
