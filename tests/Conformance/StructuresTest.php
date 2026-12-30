<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\ListObjects;
use App\Application\Objects\ListParameters;
use App\Application\PageSize;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\DbalTypeRepository;

final class StructuresTest extends ObjectsConformanceTestCase
{
    private const array CITIES = ['Lublin', 'Kraków', null, 'Lublin', 'Zamość', 'Kraków', null];

    public function testAStructureIsWrittenChangedAndTakenAway(): void
    {
        // GIVEN
        $type = $this->customer(versioned: true, audited: true);

        foreach ([
            '{"address": {"city": "Lublin", "since": "2026-12-31T00:00:00+01:00"}, "name": "a"}',
            '{"address": {"city": "Kraków", "rent": 10.5}, "name": "a"}',
            '{"name": "b"}',
            '{"address": {"city": "Zamość"}, "name": "b"}',
        ] as $revision => $json) {
            // WHEN
            $this->write($this->connection, 'customer', 1, $json);
            $object = self::repository($this->connection)->find($type, new ObjectId(self::id(1)));

            // THEN
            self::assertSame($revision + 1, $object?->revision->value);
            self::assertTrue($object->content?->equals(ObjectContentParser::parse($type->definition->fields, $json)));
            self::assertEquals(1, $this->connection->fetchOne('SELECT COUNT(*) FROM data_customer_v1_address'));
        }

        self::assertSame(['["name","address"]', '["address"]', '["name","address"]', '["address"]'], $this->connection->fetchFirstColumn('SELECT fields FROM data_customer_changes ORDER BY seq'));

        // WHEN
        self::assertSame(5, $this->restore('customer', 1, 1, 'somebody', '13:00:00'));

        // THEN
        self::assertSame(['Lublin', '2026-12-30 23:00:00', null], array_values((array) $this->connection->fetchAssociative('SELECT city, since, rent FROM data_customer_v1_address')));
    }

    public function testOnlyWhatChangedIsWritten(): void
    {
        // GIVEN
        $this->customer();
        $this->write($this->connection, 'customer', 1, '{"name": "a", "address": {"city": "Lublin"}}');
        $stored = fn(): array => [$this->connection->fetchOne('SELECT name FROM data_customer_v1'), $this->connection->fetchOne('SELECT city FROM data_customer_v1_address')];

        // The object is read for the comparison before this, so the write does not know of it.
        $change = function (string $sql): void {
            $this->connection->executeStatement($sql);
        };

        // WHEN
        $this->write($this->connection, 'customer', 1, '{"name": "b", "address": {"city": "Lublin"}}', meanwhile: static fn() => $change("UPDATE data_customer_v1_address SET city = 'x'"));

        // THEN
        self::assertSame(['b', 'x'], $stored());

        // WHEN
        $this->write($this->connection, 'customer', 1, '{"name": "b", "address": {"city": "Lublin"}}', meanwhile: static fn() => $change("UPDATE data_customer_v1 SET name = 'y'"));

        // THEN
        self::assertSame(['y', 'Lublin'], $stored());
    }

    public function testTheSameContentAgainIsNoChange(): void
    {
        // GIVEN
        $type = $this->customer();
        $this->write($this->connection, 'customer', 1, '{"address": {"city": "Lublin", "rent": 1}}');

        // WHEN
        $this->write($this->connection, 'customer', 1, '{"address": {"rent": 1.00, "city": "Lublin", "since": null}, "name": null}');

        // THEN
        self::assertSame(1, self::repository($this->connection)->find($type, new ObjectId(self::id(1)))?->revision->value);
    }

    public function testATypeMayHaveNothingButAStructure(): void
    {
        // GIVEN
        $type = $this->define('customer', [['name' => 'address', 'kind' => 'structure', 'fields' => [self::field('city', 'text')]]]);

        // WHEN
        $this->write($this->connection, 'customer', 1, '{}');
        $this->write($this->connection, 'customer', 1, '{"address": {"city": "Lublin"}}');

        // THEN
        self::assertSame('{"address":{"city":"Lublin"}}', self::repository($this->connection)->find($type, new ObjectId(self::id(1)))?->content?->toJson());
    }

    public function testObjectsAreFoundByAFieldOfAStructure(): void
    {
        // GIVEN
        $this->customers();

        foreach ([
            "address.city == 'Lublin'" => [1, 4],
            "address.city > 'Lublin'" => [5],
            "address.city in ['Zamość', 'Kraków']" => [2, 5, 6],
            'address.city == null' => [3, 7],
            "address.city == 'Lublin' and name == '4'" => [4],
            "address.city == 'Lublin' or name == '3'" => [1, 3, 4],
            "address.city == 'Kraków' and other.city == 'Kraków'" => [2, 6],
            "other.city != 'Kraków' and address.city != null" => [1, 4, 5],
        ] as $filter => $numbers) {
            // THEN
            self::assertSame($numbers, $this->pages($filter, '', 3), $filter);
            self::assertSame(array_values(array_diff(range(1, 7), $numbers)), $this->pages("not ($filter)", '', 3), $filter);
        }
    }

    public function testAStructureThatIsNotShownIsStillFoundByWhetherItHasAValue(): void
    {
        // GIVEN
        $this->customers();

        foreach (['address.city == null' => 2, 'address.city != null' => 5] as $filter => $count) {
            // WHEN
            $page = $this->listOf()(new TypeName('customer'), new ListParameters('name', $filter, '', '', new PageSize(10)));

            // THEN
            self::assertCount($count, $page->objects, $filter);
        }
    }

    public function testObjectsAreSortedByAFieldOfAStructure(): void
    {
        // GIVEN
        $this->customers();

        foreach ([1, 2, 3, 10] as $size) {
            // THEN
            self::assertSame([2, 6, 1, 4, 5, 3, 7], $this->pages('', 'address.city', $size));
            self::assertSame([5, 4, 1, 6, 2, 7, 3], $this->pages('', '-address.city', $size));
            self::assertSame([6, 4, 5, 7], $this->pages("name > '3'", 'address.city', $size));
            self::assertSame([2, 6], $this->pages("other.city == 'Kraków'", 'address.city', $size));
        }
    }

    public function testARequiredStructureIsReadWithoutLookingForThoseWithoutIt(): void
    {
        // GIVEN
        $this->define('customer', [['name' => 'address', 'kind' => 'structure', 'required' => true, 'fields' => [self::field('city', 'text', ['required' => true, 'filterable' => true, 'max_length' => 20])]]]);

        foreach (['b', 'a', 'c'] as $index => $city) {
            $this->write($this->connection, 'customer', $index + 1, json_encode(['address' => ['city' => $city]], \JSON_THROW_ON_ERROR));
        }

        // THEN
        self::assertSame([2, 1, 3], $this->pages('', 'address.city', 2));
        self::assertSame([1, 3], $this->pages("not (address.city == 'a')", '', 2));
    }

    public function testOnlyTheStructureThatWasAskedForIsRead(): void
    {
        // GIVEN
        $this->customers();

        // WHEN
        $page = $this->listOf()(new TypeName('customer'), new ListParameters('other', "address.city == 'Kraków'", '-address.city', '', new PageSize(1)));

        // THEN
        $object = $page->objects->last();
        self::assertSame(self::id(6), $object?->id->value);
        self::assertSame(['other'], array_map(static fn($field): string => $field->name->value, iterator_to_array($page->shown)));
        self::assertNotNull($object->content->valueOf(new FieldName('other')));
        self::assertNull($object->content->valueOf(new FieldName('name')));
    }

    private function customer(bool $versioned = false, bool $audited = false): Type
    {
        $city = self::field('city', 'text', ['max_length' => 20, 'filterable' => true, 'required' => true]);

        return $this->define('customer', [
            ['name' => 'name', 'kind' => 'text', 'max_length' => 20, 'filterable' => true],
            ['name' => 'address', 'kind' => 'structure', 'fields' => [$city, self::field('since', 'datetime'), self::field('rent', 'decimal', ['precision' => 10, 'scale' => 2])]],
            ['name' => 'other', 'kind' => 'structure', 'fields' => [$city]],
        ], $versioned, $audited);
    }

    private function customers(): void
    {
        $this->customer();

        foreach (self::CITIES as $index => $city) {
            $content = ['name' => (string) ($index + 1)];

            if ($city !== null) {
                $content['address'] = ['city' => $city];
            }

            if ($city === 'Kraków') {
                $content['other'] = ['city' => $city];
            }

            $this->write($this->connection, 'customer', $index + 1, json_encode($content, \JSON_THROW_ON_ERROR));
        }
    }

    /** @return list<int> the numbers of all objects, page after page */
    private function pages(string $filter, string $sort, int $size): array
    {
        $numbers = [];
        $cursor = '';

        do {
            $page = $this->listOf()(new TypeName('customer'), new ListParameters('', $filter, $sort, $cursor, new PageSize($size)));

            foreach ($page->objects as $object) {
                $numbers[] = (int) substr($object->id->value, -12);
            }

            $cursor = $page->next ?? '';
        } while ($cursor !== '');

        return $numbers;
    }

    private function listOf(): ListObjects
    {
        return new ListObjects(new GetType(new DbalTypeRepository($this->connection, new TypeDefinitionParser())), self::reader($this->connection));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function field(string $name, string $kind, array $options = []): array
    {
        return ['name' => $name, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'] + $options;
    }
}
