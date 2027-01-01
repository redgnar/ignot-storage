<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects;

use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\GetObject;
use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectDocument;
use App\Application\Objects\ObjectPage;
use App\Application\Objects\ObjectSort;
use App\Application\Objects\PageCursor;
use App\Application\Objects\PagePosition;
use App\Application\Objects\QueryFinding;
use App\Application\Objects\ReadSelection;
use App\Application\Objects\Selection\SelectedField;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Objects\WriteObject;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Application\Objects\Fake\ImmediateTransaction;
use App\Tests\Application\Objects\Fake\InMemoryObjects;
use App\Tests\Application\Objects\Filter\FilterConditions;
use App\Tests\Application\Types\Fake\InMemoryTypes;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class ListObjectsTest extends DefinitionTestCase
{
    private InMemoryTypes $types;

    private InMemoryObjects $objects;

    protected function setUp(): void
    {
        $this->types = new InMemoryTypes();
        $this->objects = new InMemoryObjects();
        $clock = new MockClock('2026-12-29 10:00:00');
        $type = Type::define($this->types->nextId(), self::parse([
            self::field(['name' => 'total', 'kind' => 'integer', 'filterable' => true, 'min' => 0]),
            self::field(['name' => 'note', 'kind' => 'text']),
            self::field(['name' => 'code', 'kind' => 'text', 'max_length' => 5, 'filterable' => true]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 5, 'filterable' => true]]),
            self::field(['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [self::field(['name' => 'name', 'max_length' => 5, 'filterable' => true])]]]),
            self::field(['name' => 'address', 'kind' => 'structure', 'fields' => [self::field(['name' => 'city', 'max_length' => 5, 'filterable' => true])]]),
        ]), $clock->now());
        $type->activate();
        $this->types->save($type);
        $write = new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving(), $clock);

        foreach (['{"total": 2, "note": "x"}', '{"total": 1, "code": "ą/?"}', '{}', '{"total": 1}'] as $index => $json) {
            $write(new TypeName('customer'), new ObjectId(self::id($index + 1)), new ObjectDocument($json), new CallerIdentity('anna'));
        }
    }

    public function testTheNextPageStartsAfterTheLastObject(): void
    {
        // WHEN
        $first = $this->list(sort: 'total', size: 2);
        $second = $this->list(sort: 'total', cursor: $first->next ?? '', size: 2);

        // THEN
        self::assertSame([2, 4], self::numbers($first));
        self::assertNotNull($first->next);
        self::assertSame([1, 3], self::numbers($second));
        self::assertNull($second->next);
    }

    public function testAPageThatIsExactlyFullIsTheLastOne(): void
    {
        self::assertNull($this->list(size: 4)->next);
        self::assertNotNull($this->list(size: 3)->next);
    }

    public function testTheSortedFieldIsNotShownUnlessItWasAskedFor(): void
    {
        // WHEN
        $page = $this->list(fields: 'note', sort: '-total', size: 1);

        // THEN
        self::assertSame(['note'], self::names($page));
        self::assertSame([4], self::numbers($this->list(fields: 'note', sort: '-total', cursor: $page->next ?? '', size: 1)));
        self::assertSame(['total', 'note', 'code', 'tags', 'items', 'address'], self::names($this->list()));
    }

    /** @param list<string> $expected the parameter and the code of each finding */
    #[DataProvider('refused')]
    public function testEverythingWrongIsReportedAtOnce(string $fields, string $sort, string $cursor, array $expected): void
    {
        try {
            // WHEN
            $this->list($fields, $sort, $cursor);
            self::fail('The list was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_map(static fn(QueryFinding $finding): string => $finding->parameter . ' ' . $finding->code, $refusal->findings));
        }
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function refused(): iterable
    {
        yield 'fields that are not there' => ['total,Total,x, note', '', '', array_fill(0, 3, 'select query.unknown_field')];
        yield 'an order by a field that is not there' => ['', '-nothing', '', ['sort query.unknown_field']];
        yield 'an order by nothing' => ['', '-', '', ['sort query.unknown_field']];
        yield 'an order by a field without an index' => ['', 'note', '', ['sort query.not_sortable']];
        yield 'an order by a list' => ['', 'tags', '', ['sort query.not_sortable']];
        yield 'an order by something in a list' => ['', '-items.name', '', ['sort query.not_sortable']];
        yield 'an order by a list of structures' => ['', 'items', '', ['sort query.not_sortable']];
        yield 'an order by what the store calls an entry' => ['', 'tags.value', '', ['sort query.unknown_field']];
        yield 'an order by a structure' => ['', 'address', '', ['sort query.not_sortable']];
        yield 'a wrong field and a wrong cursor' => ['nothing', 'total', 'x', ['select query.unknown_field', 'cursor query.not_valid']];

        foreach ([
            'no base64' => '*',
            'no JSON' => self::cursor('x'),
            'no list' => self::cursor('1'),
            'too short a list' => self::cursor('["total",1]'),
            'another order' => self::cursor('["-total",1,"' . self::id(1) . '"]'),
            'no id' => self::cursor('["total",1,"1"]'),
            'an id of another type' => self::cursor('["total",1,1]'),
            'a value of another type' => self::cursor('["total","1","' . self::id(1) . '"]'),
            'a value the field cannot have' => self::cursor('["total",-1,"' . self::id(1) . '"]'),
        ] as $name => $cursor) {
            yield 'a cursor with ' . $name => ['', 'total', $cursor, ['cursor query.not_valid']];
        }
    }

    public function testACursorNeverSaysWhichTypeAReferencePointsAt(): void
    {
        // GIVEN
        $field = LocatedField::find(self::parse([self::field(['name' => 'to', 'kind' => 'reference', 'to' => 'secret'])])->fields, 'to');
        self::assertInstanceOf(LocatedField::class, $field);
        $read = static fn(string $value): PagePosition => PageCursor::read(self::cursor(\sprintf('["to","%s","%s",1]', $value, self::id(1))), new ObjectSort($field), new MajorVersion(1));
        self::assertSame(self::id(2), $read(self::id(2))->value?->toJson());

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        $read('/objects/secret/' . self::id(2));
    }

    public function testACursorCarriesAnyText(): void
    {
        // WHEN
        $first = $this->list(sort: 'code', size: 1);

        // THEN
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $first->next ?? '');
        self::assertSame([1, 3, 4], self::numbers($this->list(sort: 'code', cursor: $first->next ?? '')));
    }

    public function testAnObjectThatIsNotThereIsNotFound(): void
    {
        // GIVEN
        $get = new GetObject(new VisibleTypes(new GetType($this->types)), new SelectionParser(new VisibleTypes(new GetType($this->types)), $this->objects), new ReadSelection($this->objects), $this->objects);

        // THEN
        self::assertSame(self::id(4), $get(Readers::ofAll('customer'), new TypeName('customer'), new ObjectId(self::id(4)))->view->id->value);
        $this->expectException(ObjectNotFound::class);

        // WHEN
        $get(Readers::ofAll('customer'), new TypeName('customer'), new ObjectId(self::id(5)));
    }

    private function list(string $fields = '', string $sort = '', string $cursor = '', int $size = 50, string $filter = '', string $type = 'customer'): ObjectPage
    {
        return new ListObjects(new VisibleTypes(new GetType($this->types)), new SelectionParser(new VisibleTypes(new GetType($this->types)), $this->objects), new ReadSelection($this->objects))(Readers::ofAll('customer', 'order'), new TypeName($type), new ListParameters($fields, $filter, $sort, $cursor, new PageSize($size)));
    }

    public function testAFilterIsPagedLikeAnythingElse(): void
    {
        // WHEN
        $first = $this->list(sort: '-total', size: 1, filter: 'total < 2 or code == null');
        $second = $this->list(sort: '-total', cursor: $first->next ?? '', filter: 'total < 2 or code == null');

        // THEN
        self::assertSame([1], self::numbers($first));
        self::assertSame([4, 2, 3], self::numbers($second));
    }

    public function testEveryConditionOnAListIsAboutAnyOfItsEntries(): void
    {
        // GIVEN
        $clock = new MockClock('2026-12-29 10:00:00');
        $type = Type::define($this->types->nextId(), new TypeDefinitionParser()->parse(self::document(['name' => 'order', 'fields' => array_map(self::field(...), FilterConditions::LISTS)])), $clock->now());
        $type->activate();
        $this->types->save($type);
        $write = new WriteObject(new GetType($this->types), new ImmediateTransaction(), $this->objects, $this->objects->saving(), $clock);

        foreach (FilterConditions::entries() as $number => $places) {
            $write(new TypeName('order'), new ObjectId(self::id($number)), new ObjectDocument(FilterConditions::document($places)), new CallerIdentity('anna'));
        }

        foreach (FilterConditions::onLists() as $condition => $numbers) {
            // THEN
            self::assertSame($numbers, self::numbers($this->list(filter: $condition, type: 'order')), $condition);
        }
    }

    public function testAWrongFilterIsReportedWithTheRest(): void
    {
        try {
            // WHEN
            $this->list('nothing', 'note', filter: 'note == 1 or other == 1');
            self::fail('The list was accepted.');
        } catch (QueryNotValid $refusal) {
            // THEN
            self::assertSame(
                ['select query.unknown_field', 'filter query.not_filterable', 'filter query.unknown_field', 'sort query.not_sortable'],
                array_map(static fn(QueryFinding $finding): string => $finding->parameter . ' ' . $finding->code, $refusal->findings),
            );
        }
    }

    /** @return list<int> */
    private static function numbers(ObjectPage $page): array
    {
        $numbers = [];

        foreach ($page->objects as $object) {
            $numbers[] = (int) substr($object->view->id->value, -12);
        }

        return $numbers;
    }

    /** @return list<string> */
    private static function names(ObjectPage $page): array
    {
        return array_values(array_map(static fn(SelectedField $selected): string => $selected->field->name->value, iterator_to_array($page->objects->last()->selection->fields ?? [])));
    }

    private static function cursor(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    private static function id(int $number): string
    {
        return \sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number);
    }
}
