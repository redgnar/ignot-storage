<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\DriverManager;
use Ingot\JsonPointer;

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
        // The orders, their items, the customers on one level, their tags, the ids of the addresses and the addresses.
        self::assertSame(6, $connection->reads);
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

        ini_set('memory_limit', '256M');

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

    private function page(string $type, string $select, int $size, ?ObjectReader $reader = null): ObjectPage
    {
        return $this->listObjects($reader)(new TypeName($type), new ListParameters($select, '', '', '', new PageSize($size)));
    }

    private static function number(ShownObject|ObjectId $object): int
    {
        return (int) substr($object instanceof ObjectId ? $object->value : $object->view->id->value, -12);
    }
}
