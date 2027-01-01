<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalTypeRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ingot\JsonPointer;
use PHPUnit\Framework\Attributes\DataProvider;

final class SelectionTest extends ObjectsConformanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $inner = ['classification' => 'public', 'description' => 'A field.'];
        $this->define('customer', [
            ['name' => 'name', 'kind' => 'text'],
            ['name' => 'seat', 'kind' => 'structure', 'fields' => [['name' => 'city', 'kind' => 'text'] + $inner, ['name' => 'street', 'kind' => 'text'] + $inner]],
            ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text']],
        ]);
        $this->define('address', [['name' => 'customer', 'kind' => 'reference', 'to' => 'customer', 'on_delete' => 'cascade', 'required' => true], ['name' => 'city', 'kind' => 'text']]);
        $this->define('order', [
            ['name' => 'customer', 'kind' => 'reference', 'to' => 'customer'],
            ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [['name' => 'for', 'kind' => 'reference', 'to' => 'customer'] + $inner]]],
        ]);
    }

    public function testAPageIsReadWithAFixedNumberOfQueries(): void
    {
        // GIVEN
        foreach (range(1, 3) as $customer) {
            $this->write($this->connection, 'customer', $customer, \sprintf('{"name":"c%d","seat":{"city":"Lublin"},"tags":["a","b"]}', $customer));

            // Written backwards, and more than one page holds.
            foreach ($customer === 3 ? [] : range($customer * 100 + 20, $customer * 100 + 1 - $customer % 2) as $address) {
                $this->write($this->connection, 'address', $address, \sprintf('{"customer":"%s","city":"x%d"}', self::id($customer), $address));
            }

        }

        foreach (range(1, 3) as $number) {
            $this->write($this->connection, 'order', $number, \sprintf('{"customer":"%s","items":[{"for":"%s"},{"for":"%1$s"}]}', self::id($number), self::id(3)));
        }

        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());

        // WHEN
        $page = $this->page('order', 'customer{name,tags,address{city}},items{for{name,seat}}', 3, self::reader($connection));

        // THEN
        // The ids of the orders, the orders, their items, the customers on one level, their tags, the ids of the addresses and the addresses. And the
        // length of the texts of the customers, of their tags and of the addresses.
        self::assertSame(10, $connection->reads);
        $connection->close();
        $found = [];

        foreach ($page->objects as $order) {
            $customer = $order->openedAt(JsonPointer::fromString('/customer'));
            $third = $order->openedAt(JsonPointer::fromString('/items/0/for'));
            self::assertNotNull($customer);
            self::assertSame('c3', $third?->view->content->valueOf(new FieldName('name'))?->toJson());
            self::assertEquals((object) ['city' => 'Lublin'], $third->view->content->valueOf(new FieldName('seat'))?->toJson());
            self::assertSame(['a', 'b'], $customer->view->content->valueOf(new FieldName('tags'))?->toJson());
            $addresses = $customer->dependents()['address'];
            $found[] = [array_map(self::number(...), $addresses->objects), $addresses->next !== null];
        }

        self::assertSame([[range(100, 119), true], [range(201, 220), false], [[], false]], $found);
    }

    public function testWhatIsOpenedIsOfTheSameMoment(): void
    {
        // GIVEN
        $this->write($this->connection, 'customer', 1, '{"name":"before"}');
        $this->write($this->connection, 'order', 1, \sprintf('{"customer":"%s"}', self::id(1)));
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $connection->afterTheFirst = function (): void {
            $this->write($this->otherConnection(), 'customer', 1, '{"name":"after"}');
        };

        // WHEN
        $customer = $this->page('order', 'customer{name}', 1, self::reader($connection))->objects->last()?->openedAt(JsonPointer::fromString('/customer'));
        $connection->close();

        // THEN
        self::assertSame('{"name":"before"}', $customer?->view->content->toJson());
        self::assertSame('{"name":"after"}', $this->page('customer', 'name', 1)->objects->last()?->view->content->toJson());
    }

    public function testWhatIsOpenedCountsWithTheLists(): void
    {
        // GIVEN
        $tags = array_fill(0, 1000, 'x');

        foreach (range(1, 101) as $number) {
            $this->write($this->connection, 'customer', $number, json_encode(['name' => 'a', 'tags' => $number === 101 ? \array_slice($tags, 0, 900) : $tags], \JSON_THROW_ON_ERROR));
        }

        $customers = static fn(int $from, int $to): string => json_encode(['items' => array_map(static fn(int $number): array => ['for' => self::id($number)], range($from, $to))], \JSON_THROW_ON_ERROR);
        // 99 entries, 99 customers with one column and a list each, and 99 000 tags. Then one more customer.
        $this->write($this->connection, 'order', 1, $customers(1, 99));

        // THEN
        self::assertCount(1, $this->page('order', 'items{for{tags}}', 1)->objects);
        $this->write($this->connection, 'order', 1, $customers(1, 100));

        try {
            // WHEN
            $this->page('order', 'items{for{tags}}', 1);
            self::fail('The page was read.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame(['select', 'query.too_many_values'], [$refusal->findings[0]->parameter, $refusal->findings[0]->code]);
        }
    }

    public function testManyOwnersAreAskedForInParts(): void
    {
        // GIVEN
        foreach (range(1, 101) as $number) {
            $this->write($this->connection, 'customer', $number, '{}');
            $this->write($this->connection, 'address', $number, \sprintf('{"customer":"%s"}', self::id($number)));
        }

        $this->write($this->connection, 'order', 1, json_encode(['items' => array_map(static fn(int $number): array => ['for' => self::id($number)], range(1, 101))], \JSON_THROW_ON_ERROR));

        // WHEN
        $order = $this->page('order', 'items{for{address{city}}}', 1)->objects->last();

        // THEN
        $found = [];

        foreach (range(0, 100) as $at) {
            array_push($found, ...array_map(self::number(...), $order?->openedAt(JsonPointer::fromString("/items/$at/for"))?->dependents()['address']->objects ?? []));
        }

        self::assertSame(range(1, 101), $found);
    }

    #[DataProvider('texts')]
    public function testLongTextsAreRefusedBeforeTheyAreRead(string $select, string $document): void
    {
        // GIVEN
        foreach (range(1, 11) as $number) {
            $this->write($this->connection, 'customer', $number, \sprintf($document, str_repeat('ą', $number === 11 ? 1 : 1_000_000)));
        }

        $reader = self::reader($this->connection);
        $read = fn(): ObjectViews => $reader->snapshot(function (ObjectSnapshot $snapshot) use ($select): ObjectViews {
            $type = new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser()))(new TypeName('customer'));
            $fields = array_filter(iterator_to_array($type->definition->fields), static fn(Field $field): bool => $field->name->value === $select);

            return $snapshot->read(ObjectQuery::named(VisibleType::everything($type), new Fields(...array_values($fields)), new ObjectIds(...array_map(static fn(int $number): ObjectId => new ObjectId(self::id($number)), range(1, 11)))));
        });

        try {
            // WHEN
            $read();
            self::fail('The texts were read.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame(['select', 'query.too_large'], [$refusal->findings[0]->parameter, $refusal->findings[0]->code]);
        }

        $this->write($this->connection, 'customer', 11, '{}');
        self::assertCount(11, $read());
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'in a field' => ['name', '{"name":"%s"}'];
        yield 'in a structure' => ['seat', '{"seat":{"city":"%s"}}'];
        yield 'in a list' => ['tags', '{"tags":["%s"]}'];
    }

    public function testTheTextsOfEveryLevelCountTogether(): void
    {
        // GIVEN
        $text = str_repeat('x', 1_000_000);

        foreach (range(1, 6) as $number) {
            $this->write($this->connection, 'customer', $number, \sprintf('{"name":"%s"}', $text));
            $this->write($this->connection, 'address', $number, \sprintf('{"customer":"%s","city":"%s"}', self::id($number), $text));
        }


        // THEN
        $this->expectException(QueryNotValid::class);

        // WHEN
        self::reader($this->connection)->snapshot(function (ObjectSnapshot $snapshot): void {
            $types = new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser()));
            $ids = new ObjectIds(...array_map(static fn(int $number): ObjectId => new ObjectId(self::id($number)), range(1, 6)));

            foreach (['customer', 'address'] as $name) {
                $type = $types(new TypeName($name));
                $snapshot->read(ObjectQuery::named(VisibleType::everything($type), $type->definition->fields, $ids));
            }
        });
    }

    public function testEveryLevelIsReadWithinTheSameTime(): void
    {
        // GIVEN
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return; // It cannot be told how long a query may take.
        }

        $this->write($this->connection, 'customer', 1, '{"name":"x"}');
        $this->write($this->connection, 'order', 1, \sprintf('{"customer":"%s"}', self::id(1)));
        $connection = DriverManager::getConnection(['wrapperClass' => InterruptedConnection::class] + $this->connection->getParams());
        $other = $this->otherConnection();
        // The first query leaves a tenth of a second, and the table of the second is locked.
        $connection->afterTheFirst = static function () use ($other): void {
            usleep(900_000);
            $other->getDatabasePlatform() instanceof PostgreSQLPlatform
                ? $other->executeStatement('BEGIN; LOCK TABLE data_customer_v1')
                : $other->executeStatement('LOCK TABLES data_customer_v1 WRITE');
        };
        $start = microtime(true);

        // WHEN
        try {
            $this->page('order', 'customer{name}', 1, self::reader($connection, 1));
            self::fail('The object was read.');
        } catch (ReadInterrupted) {
            // THEN
            self::assertLessThan(1.6, microtime(true) - $start);
        } finally {
            $other->close();
            $connection->close();
        }
    }

    public function testAnObjectWithAllTheTextsItCanHaveIsOpened(): void
    {
        // GIVEN
        $inner = array_map(static fn(int $number): array => ['name' => 't' . $number, 'kind' => 'text', 'classification' => 'public', 'description' => 'A field.'], range(1, 100));
        $this->define('wide', array_map(static fn(int $number): array => ['name' => 's' . $number, 'kind' => 'structure', 'fields' => $inner], range(1, 10)));
        $this->define('holder', [['name' => 'wide', 'kind' => 'reference', 'to' => 'wide']]);
        $this->write($this->connection, 'wide', 1, '{"s10":{"t100":"x"}}');
        $this->write($this->connection, 'holder', 1, \sprintf('{"wide":"%s"}', self::id(1)));

        // WHEN
        $wide = $this->page('holder', 'wide{*}', 1)->objects->last()?->openedAt(JsonPointer::fromString('/wide'));

        // THEN
        self::assertSame('{"s10":{"t100":"x"}}', $wide?->view->content->toJson());
    }

    public function testAddressesCountAsTexts(): void
    {
        // GIVEN
        $this->define('page', [['name' => 'links', 'kind' => 'list', 'of' => ['kind' => 'external_address']]]);
        $this->define('site', [['name' => 'pages', 'kind' => 'list', 'of' => ['kind' => 'reference', 'to' => 'page']]]);
        $links = json_encode(['links' => array_fill(0, 1000, 'https://example.com/' . str_repeat('x', 2000))], \JSON_THROW_ON_ERROR);

        foreach (range(1, 5) as $number) {
            $this->write($this->connection, 'page', $number, $links);
        }

        $this->write($this->connection, 'site', 1, json_encode(['pages' => array_map(self::id(...), range(1, 5))], \JSON_THROW_ON_ERROR));

        try {
            // WHEN
            $this->page('site', 'pages{links}', 1);
            self::fail('The page was read.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertStringContainsString('characters', $refusal->findings[0]->message);
        }
    }

    private function page(string $type, string $select, int $size, ?ObjectReader $reader = null): ObjectPage
    {
        return $this->listObjects($reader)($this->everybody(), new TypeName($type), new ListParameters($select, '', '', '', new PageSize($size)));
    }

    private static function number(ShownObject|ObjectId $object): int
    {
        return (int) substr($object instanceof ObjectId ? $object->value : $object->view->id->value, -12);
    }
}
