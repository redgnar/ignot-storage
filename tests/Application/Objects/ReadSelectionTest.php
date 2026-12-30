<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\GetObject;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\OpeningBudget;
use App\Application\Objects\ReadSelection;
use App\Application\Objects\ShownObject;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;
use Ingot\JsonPointer;

final class ReadSelectionTest extends SelectionTestCase
{
    public function testAReferenceIsOpenedWhereverItIs(): void
    {
        // GIVEN
        $this->write('customer', 1, '{"name": "Anna"}');
        $this->write('customer', 2, '{"name": "Ewa", "parent": "1"}');
        $this->write('address', 11, '{"customer": "2", "city": "Lublin"}');
        $this->write('order', 21, '{"customer": "2", "delivery": {"to": "11"}, "items": [{"name": "a"}, {"for": "1"}, {"for": "2"}], "others": ["1", "2"]}');

        // WHEN
        $order = $this->get('order', 21, 'customer{parent{name}},delivery{to{city}},items{for{name}},others');

        // THEN
        self::assertSame(self::ids('{"parent":"1","name":"Ewa"}'), self::shown($order, '/customer'));
        self::assertSame('{"name":"Anna"}', self::shown($order->openedAt(JsonPointer::fromString('/customer')), '/parent'));
        self::assertNotNull($order->openedAt(JsonPointer::fromString('/delivery/to')));
        self::assertSame([false, true, true], array_map(static fn(int $at): bool => $order->openedAt(JsonPointer::fromString(\sprintf('/items/%d/for', $at))) !== null, [0, 1, 2]));
        self::assertNull($order->openedAt(JsonPointer::fromString('/others/0')));
    }

    public function testAnObjectOnTheWayStaysAnId(): void
    {
        // GIVEN
        $this->write('customer', 1, '{"name": "Anna"}');
        $this->write('customer', 2, '{"name": "Ewa", "parent": "1"}');
        $this->write('customer', 1, '{"name": "Anna", "parent": "2"}');
        $this->write('address', 1, '{"customer": "1", "city": "Lublin"}');

        // WHEN
        $customer = $this->get('customer', 1, 'parent{parent{name}},address{customer{name},city}');

        // THEN
        $parent = $customer->openedAt(JsonPointer::fromString('/parent'));
        self::assertNotNull($parent);
        self::assertNull($parent->openedAt(JsonPointer::fromString('/parent')));
        $addresses = $customer->dependents()['address']->objects;
        // An address has the same id here, and is another object.
        self::assertInstanceOf(ShownObject::class, $addresses[0]);
        self::assertNull($addresses[0]->openedAt(JsonPointer::fromString('/customer')));
    }

    public function testEveryOwnerShowsTheFirstOfWhatDependsOnIt(): void
    {
        // GIVEN
        foreach ([1, 2, 3] as $customer) {
            $this->write('customer', $customer, '{}');
        }

        foreach (range(120, 100) as $number) {
            $this->write('address', $number, '{"customer": "1"}');
            $this->write('address', $number + 100, $number === 100 ? '{"customer": "1"}' : '{"customer": "2"}');
        }

        $list = new ListObjects(new GetType($this->types), $this->parser(), new ReadSelection($this->objects));

        // WHEN
        $page = $list(new TypeName('customer'), new ListParameters('address{city}', '', '-id', '', new PageSize(3)));

        // THEN
        $found = [];

        foreach ($page->objects as $object) {
            $found[] = [array_map(self::number(...), $object->dependents()['address']->objects), $object->dependents()['address']->next !== null];
        }

        self::assertSame([[[], false], [range(201, 220), false], [range(100, 119), true]], $found);

        // WHEN
        $next = $page->objects->last()?->dependents()['address']->next;
        $rest = $list(new TypeName('address'), new ListParameters('', \sprintf("customer == '%s'", self::id(1)), '', $next ?? '', new PageSize(10)));

        // THEN
        self::assertSame([120, 200], array_map(self::number(...), iterator_to_array($rest->objects)));
    }

    public function testATypeThatDependsOnItself(): void
    {
        // GIVEN
        $this->write('node', 1, '{"up": "1"}');
        $this->write('node', 2, '{"up": "1"}');
        $this->write('node', 3, '{"up": "2"}');

        // WHEN
        $node = $this->get('node', 1, 'node{node{*}}');

        // THEN
        [$itself, $child] = $node->dependents()['node']->objects;
        self::assertInstanceOf(ObjectId::class, $itself);
        self::assertInstanceOf(ShownObject::class, $child);
        self::assertSame([3], array_map(self::number(...), $child->dependents()['node']->objects));
    }

    public function testThereIsALimitOfOpenedObjects(): void
    {
        // GIVEN
        $this->write('customer', 1, '{}');
        $document = static fn(int $count): string => json_encode(['others' => array_fill(0, $count, '1')], \JSON_THROW_ON_ERROR);

        foreach (range(1, 10) as $number) {
            $this->write('order', $number, $document(OpeningBudget::MAX_OBJECTS / 10));
        }

        $list = fn(): ObjectPage => new ListObjects(new GetType($this->types), $this->parser(), new ReadSelection($this->objects))(new TypeName('order'), new ListParameters('others{name}', '', '', '', new PageSize(100)));

        // THEN
        self::assertCount(10, $list()->objects);
        $this->write('order', 11, $document(1));

        try {
            // WHEN
            $list();
            self::fail('The list was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame(['select', 'query.too_many_objects'], [$refusal->findings[0]->parameter, $refusal->findings[0]->code]);
        }
    }

    public function testThereIsALimitOfTheAnswer(): void
    {
        // GIVEN
        $others = static fn(int $count): string => json_encode(['others' => array_fill(0, $count, '1')], \JSON_THROW_ON_ERROR);
        // "name":"…", takes 20 000 bytes.
        $this->write('customer', 1, json_encode(['name' => str_repeat('x', 19_990)], \JSON_THROW_ON_ERROR));
        $this->write('order', 1, $others(500));

        // THEN
        self::assertSame(self::id(1), $this->get('order', 1, 'others{name}')->view->id->value);
        $this->write('order', 1, $others(501));

        try {
            // WHEN
            $this->get('order', 1, 'others{name}');
            self::fail('The object was shown.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame(['select', 'query.too_large'], [$refusal->findings[0]->parameter, $refusal->findings[0]->code]);
        }
    }

    public function testDependentObjectsCountInTheAnswerToo(): void
    {
        // GIVEN
        $this->write('customer', 1, '{}');
        $this->write('address', 1, json_encode(['customer' => '1', 'city' => str_repeat('x', 20_000)], \JSON_THROW_ON_ERROR));
        $this->write('order', 1, json_encode(['others' => array_fill(0, 500, '1')], \JSON_THROW_ON_ERROR));

        // THEN
        $this->expectException(QueryNotValid::class);

        // WHEN
        $this->get('order', 1, 'others{address{city}}');
    }

    public function testDependentObjectsCountAmongTheOpenedOnes(): void
    {
        // GIVEN
        $others = static fn(int $count): string => json_encode(['others' => array_fill(0, $count, '1')], \JSON_THROW_ON_ERROR);
        $this->write('customer', 1, '{}');

        // One more than an owner shows.
        foreach (range(1, 21) as $number) {
            $this->write('address', $number, '{"customer": "1"}');
        }

        $this->write('order', 1, $others(476));
        $this->write('customer', 2, '{}');

        // THEN
        // 476 customers with 20 addresses each are 9996 objects.
        self::assertSame(self::id(1), $this->get('order', 1, 'others{address{city}}')->view->id->value);
        $this->write('order', 1, $others(477));

        try {
            // WHEN
            $this->get('order', 1, 'others{address{city}}');
            self::fail('The object was shown.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame('query.too_many_objects', $refusal->findings[0]->code);
        }
    }

    public function testEmptyFieldsCountInTheAnswer(): void
    {
        // GIVEN
        $this->write('order', 1, json_encode(['items' => array_fill(0, 198, ['name' => 'x'])], \JSON_THROW_ON_ERROR));
        $this->write('customer', 1, '{}');
        $this->write('link', 1, json_encode(['orders' => array_fill(0, 250, '1')], \JSON_THROW_ON_ERROR));

        // THEN
        // Two empty fields, the list, and 198 entries with a name each are 399 values, and an empty one more is 400.
        self::assertSame(self::id(1), $this->get('link', 1, 'orders{number,delivery,items{name,for}}')->view->id->value);

        self::assertSame(self::id(1), $this->get('link', 1, 'orders{number,delivery,customer,items{name,for}}')->view->id->value);

        try {
            // WHEN
            $this->get('link', 1, 'orders{*}');
            self::fail('The object was shown.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame('query.too_many_values', $refusal->findings[0]->code);
        }
    }

    public function testNothingIsKeptAfterTheAnswer(): void
    {
        // GIVEN
        $this->write('customer', 1, '{}');
        $this->write('address', 1, '{"customer": "1"}');
        $this->write('order', 1, '{"customer": "1"}');
        $order = $this->get('order', 1, 'customer{address{city}}');
        $kept = \WeakReference::create($order->openedAt(JsonPointer::fromString('/customer')) ?? self::fail('It is not opened.'));
        self::assertNotNull($kept->get());

        // WHEN
        unset($order);

        // THEN
        self::assertNull($kept->get());
    }

    public function testOnlyWhatIsShownCounts(): void
    {
        // GIVEN
        $this->write('customer', 2, '{}');
        $this->write('customer', 1, json_encode(['name' => str_repeat('x', 100_000), 'parent' => '2'], \JSON_THROW_ON_ERROR));
        $this->write('order', 1, json_encode(['customer' => '1', 'others' => array_fill(0, 1000, '1')], \JSON_THROW_ON_ERROR));

        // WHEN
        $order = $this->get('order', 1, 'customer{name},others{parent}');

        // THEN
        self::assertNotNull($order->openedAt(JsonPointer::fromString('/others/999')));
    }

    private function get(string $type, int $number, string $select): ShownObject
    {
        return new GetObject(new GetType($this->types), $this->parser(), new ReadSelection($this->objects), $this->objects)(new TypeName($type), new ObjectId(self::id($number)), $select);
    }

    private static function number(ShownObject|ObjectId $object): int
    {
        return (int) substr($object instanceof ObjectId ? $object->value : $object->view->id->value, -12);
    }

    private static function shown(?ShownObject $object, string $at): string
    {
        $opened = $object?->openedAt(JsonPointer::fromString($at));
        self::assertNotNull($opened);

        return $opened->view->content->toJson();
    }
}
