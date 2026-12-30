<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\GetObject;
use App\Application\Objects\ListParameters;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\ReadSelection;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalObjectRegistry;
use App\Infrastructure\Persistence\DbalTypeRepository;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReadObjectsTest extends ObjectsConformanceTestCase
{
    /**
     * @param array<string, mixed> $field
     * @param list<string> $values in JSON, in ascending order
     */
    #[DataProvider('kinds')]
    public function testEveryKindIsSortedTheSameWayOnEveryPage(array $field, array $values): void
    {
        // GIVEN
        $this->define('order', [$field + ['name' => 'value', 'filterable' => true]]);
        // Every value belongs to two objects, and two objects have none.
        $written = [...$values, 'null', ...$values, 'null'];
        $count = \count($values);

        foreach (array_reverse($written, true) as $index => $value) {
            $this->write($this->connection, 'order', $index + 1, \sprintf('{"value": %s}', $value));
        }

        $ascending = $descending = [];

        for ($place = 0; $place < $count; ++$place) {
            array_push($ascending, $place + 1, $place + $count + 2);
            array_unshift($descending, $place + $count + 2, $place + 1);
        }

        // THEN
        foreach ([1, 2, 3, 100] as $size) {
            self::assertSame([...$ascending, $count + 1, 2 * $count + 2], $this->pages('value', $size));
            self::assertSame([...$descending, 2 * $count + 2, $count + 1], $this->pages('-value', $size));
        }
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function kinds(): iterable
    {
        yield 'text' => [['kind' => 'text', 'max_length' => 20], ['""', '" a"', '"10"', '"9"', '"Z"', '"a"', '"a "', '"b"', '"ą"', '"😀"']];
        yield 'integer' => [['kind' => 'integer'], ['-9223372036854775808', '-1', '0', '9', '10', '9223372036854775806', '9223372036854775807']];
        yield 'decimal' => [['kind' => 'decimal', 'precision' => 15, 'scale' => 2], ['-9999999999999.99', '-9999999999999.98', '-0.01', '0', '0.1', '9.5', '10', '9999999999999.98', '9999999999999.99']];
        yield 'fraction' => [['kind' => 'decimal', 'precision' => 15, 'scale' => 15], ['0.1', '0.3', '0.300000000000001', '0.999999999999999']];
        yield 'date' => [['kind' => 'date'], ['"0001-01-01"', '"2026-12-31"', '"9999-12-31"']];
        yield 'datetime' => [['kind' => 'datetime'], ['"0001-01-01T00:00:00Z"', '"2026-12-31T23:59:59+02:00"', '"2026-12-31T23:59:59Z"', '"9999-12-31T23:59:59Z"']];
        yield 'boolean' => [['kind' => 'boolean'], ['false', 'true']];
        yield 'choice' => [['kind' => 'choice', 'options' => ['b', '10', 'B', '9']], ['"10"', '"9"', '"B"', '"b"']];
    }

    public function testObjectsAreListedByTheirId(): void
    {
        // GIVEN
        $this->define('order', [['name' => 'number', 'kind' => 'integer']]);

        foreach ([3, 1, 2] as $number) {
            $this->write($this->connection, 'order', $number, '{}');
        }

        // THEN
        self::assertSame([1, 2, 3], $this->pages('', 1));
        self::assertSame([1, 2, 3], $this->pages('id', 2));
        self::assertSame([3, 2, 1], $this->pages('-id', 2));
    }

    public function testAMandatoryFieldIsPagedToTheEnd(): void
    {
        // GIVEN
        $this->define('order', [['name' => 'number', 'kind' => 'integer', 'filterable' => true, 'required' => true]]);
        $this->write($this->connection, 'order', 1, '{"number": 1}');
        $this->write($this->connection, 'order', 2, '{"number": 1}');

        // THEN
        self::assertSame([1, 2], $this->pages('number', 1));
    }

    public function testOnlyTheFieldsThatWereAskedForAreRead(): void
    {
        // GIVEN
        $this->define('order', [
            ['name' => 'number', 'kind' => 'integer', 'required' => true],
            ['name' => 'order', 'kind' => 'text'],
            ['name' => 'status', 'kind' => 'text'],
        ]);
        $this->write($this->connection, 'order', 1, '{"number": 1, "order": "a", "status": "b"}');

        // WHEN
        $object = $this->page(new ListParameters('status,order', '', '', '', new PageSize(1)))->objects->last()?->view;

        // THEN
        self::assertNotNull($object);
        self::assertSame([null, 'a', 'b'], array_map(
            static fn(string $name): mixed => $object->content->valueOf(new FieldName($name))?->toJson(),
            ['number', 'order', 'status'],
        ));
    }

    public function testOneObjectSaysWhoWroteItAndWhen(): void
    {
        // GIVEN
        $this->define('order', [['name' => 'number', 'kind' => 'integer']]);
        $this->write($this->connection, 'order', 1, '{"number": 1}', 'anna', '10:00:00');
        $this->write($this->connection, 'order', 1, '{"number": 2}', 'jan', '11:00:00');
        $this->write($this->connection, 'order', 2, '{"number": 3}');

        // WHEN
        $object = new GetObject($this->getType(), $this->selections(), new ReadSelection(self::reader($this->connection)), new DbalObjectRegistry($this->connection))(new TypeName('order'), new ObjectId(self::id(1)))->view;

        // THEN
        self::assertSame([self::id(1), 2, 2], [$object->id->value, $object->revision->value, $object->content->valueOf(new FieldName('number'))?->toJson()]);
        // The clock of the test is an hour ahead of UTC.
        self::assertSame(['anna', '2026-12-29T09:00:00+00:00'], [$object->created->by->value, $object->created->at->format(\DATE_ATOM)]);
        self::assertSame(['jan', '2026-12-29T10:00:00+00:00'], [$object->changed->by->value, $object->changed->at->format(\DATE_ATOM)]);
    }

    /** @return list<int> the numbers of the objects on all pages */
    private function pages(string $sort, int $size): array
    {
        $numbers = [];
        $cursor = '';

        do {
            $page = $this->page(new ListParameters('', '', $sort, $cursor, new PageSize($size)));
            self::assertLessThanOrEqual($size, \count($page->objects));

            foreach ($page->objects as $object) {
                $numbers[] = (int) substr($object->view->id->value, -12);
            }

            $cursor = $page->next ?? '';
        } while ($cursor !== '' && \count($numbers) < 100);

        return $numbers;
    }

    private function page(ListParameters $parameters): ObjectPage
    {
        return $this->listObjects()(new TypeName('order'), $parameters);
    }

    private function getType(): GetType
    {
        return new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser()));
    }
}
