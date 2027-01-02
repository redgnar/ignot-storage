<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaxItems;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\Value\IntegerValue;
use App\Domain\Types\Value\ListValue;
use App\Tests\Domain\Types\DefinitionTestCase;

final class ListFieldTest extends DefinitionTestCase
{
    public function testItIsWrittenBackAsItWasDefined(): void
    {
        // GIVEN
        $lists = [
            self::list(['kind' => 'structure', 'fields' => [self::field(['name' => 'quantity', 'kind' => 'integer', 'min' => 1, 'required' => true, 'filterable' => true])]], ['max_items' => 200, 'required' => true]),
            self::list(['kind' => 'text', 'max_length' => 30, 'filterable' => true], ['name' => 'tags']),
        ];
        $parser = new TypeDefinitionParser();

        // WHEN
        $definition = self::parse($lists);
        $document = json_decode($parser->write($definition), flags: \JSON_THROW_ON_ERROR);

        // THEN
        self::assertInstanceOf(\stdClass::class, $document);
        self::assertEquals(json_decode(json_encode($lists, \JSON_THROW_ON_ERROR)), $document->fields);
        self::assertTrue($parser->parse($parser->write($definition))->equals($definition));
    }

    public function testItsEntriesShareWhatDescribesTheList(): void
    {
        // WHEN
        $list = self::firstOf(self::parse([self::list(['kind' => 'integer'], ['classification' => 'pii', 'description' => 'Some numbers.'])])->fields);

        // THEN
        self::assertInstanceOf(ListField::class, $list);
        self::assertSame(['value', 'pii', 'Some numbers.'], [$list->of->name->value, $list->of->classification->value, $list->of->description->value]);
        self::assertSame(1000, $list->maxItems->value);
    }

    public function testEveryFindingIsAtItsOwnPlace(): void
    {
        self::assertRefused([
            '/fields/0/of schema.required',
            '/fields/1/of schema.type',
            '/fields/2/of/kind definition.unknown_kind',
            '/fields/3/of/kind definition.unknown_kind',
            '/fields/4/max_items schema.maximum',
            '/fields/4/filterable schema.additionalProperties',
            '/fields/4/of/name schema.additionalProperties',
            '/fields/4/of/required schema.additionalProperties',
            '/fields/4/of/deprecated schema.additionalProperties',
            '/fields/4/of/min schema.anyOf',
            '/fields/5/of/fields/0/kind definition.unknown_kind',
            '/fields/5/of/fields/1/name schema.pattern',
            '/fields/6/of/fields schema.required',
        ], self::document(['fields' => [
            self::field(['name' => 'a', 'kind' => 'list']),
            self::list(1),
            self::list([]),
            self::list(['kind' => 'list', 'of' => ['kind' => 'text']]),
            self::list(['kind' => 'integer', 'name' => 'x', 'required' => true, 'deprecated' => 'Use b.', 'min' => 'x'], ['max_items' => 1001, 'filterable' => true]),
            self::list(['kind' => 'structure', 'fields' => [self::list(['kind' => 'text']), self::field(['name' => 'X'])]]),
            self::list(['kind' => 'structure']),
        ]]));
        self::assertRefused([
            '/fields/0/of/fields/1/name definition.duplicate_name',
            '/fields/0/of/fields/1/max definition.max_below_min',
            '/fields/1/of/max_length definition.too_long_to_filter',
            '/fields/2/of/options/1 definition.duplicate_option',
            '/fields/3/of/filterable definition.not_filterable',
        ], self::document(['fields' => [
            self::list(['kind' => 'structure', 'fields' => [self::field([]), self::field(['kind' => 'integer', 'min' => 1, 'max' => 0])]], ['name' => 'a']),
            self::list(['kind' => 'text', 'filterable' => true], ['name' => 'b']),
            self::list(['kind' => 'choice', 'options' => ['a', 'a']], ['name' => 'c']),
            self::list(['kind' => 'external_address', 'filterable' => true], ['name' => 'd']),
        ]]));
    }

    public function testAListHasRoomForAnEntryAtLeast(): void
    {
        self::assertCount(1, self::parse([self::list(['kind' => 'text'], ['max_items' => 1])])->fields);
        self::assertCount(1, self::parse([self::list(['kind' => 'text'], ['max_items' => 1000])])->fields);
        self::assertRefused(['/fields/0/max_items schema.minimum'], self::document(['fields' => [self::list(['kind' => 'text'], ['max_items' => 0])]]));
    }

    public function testItsFieldsDoNotCountAmongThoseOfTheObject(): void
    {
        // GIVEN
        $filterable = static fn(int $count): array => array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'kind' => 'text', 'max_length' => 45, 'filterable' => true]), range(1, $count));

        // THEN
        self::assertCount(34, self::parse([...$filterable(32), self::list(['kind' => 'structure', 'fields' => $filterable(32)]), self::list(['kind' => 'text', 'max_length' => 255, 'filterable' => true], ['name' => 'tags'])])->fields);
    }

    public function testATypeHasAtMostTenStructuresAndLists(): void
    {
        // GIVEN
        $structures = array_map(static fn(int $number): \stdClass => self::field(['name' => 's' . $number, 'kind' => 'structure', 'fields' => [self::field([])]]), range(1, 5));
        $lists = static fn(int $count): array => array_map(static fn(int $number): \stdClass => self::list(['kind' => 'text'], ['name' => 'l' . $number]), range(1, $count));

        // THEN
        self::assertCount(10, self::parse([...$structures, ...$lists(5)])->fields);
        self::assertRefused(['/fields/10/kind definition.too_many_parts'], self::document(['fields' => [...$structures, ...$lists(6)]]));
    }

    public function testItHoldsNoOtherList(): void
    {
        // GIVEN
        $list = self::firstOf(self::parse([self::list(['kind' => 'text'])])->fields);

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new ListField($list->name, $list->classification, $list->description, $list);
    }

    public function testAValueHasAsManyEntriesAsAllowed(): void
    {
        // GIVEN
        $entry = new IntegerValue(1);

        // THEN
        self::assertSame([$entry, $entry], new ListValue(new MaxItems(2), ...['a' => $entry, 'b' => $entry])->entries);

        foreach ([[], [$entry, $entry, $entry]] as $entries) {
            try {
                // WHEN
                new ListValue(new MaxItems(2), ...$entries);
                self::fail('The list was accepted.');
            } catch (ValueNotValid $refusal) {
                // THEN
                self::assertSame($entries === [] ? 'A list has at least one entry.' : 'The list has at most 2 entries.', $refusal->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $members */
    private static function list(mixed $of, array $members = []): \stdClass
    {
        return self::field($members + ['name' => 'items', 'kind' => 'list', 'of' => \is_array($of) ? (object) $of : $of]);
    }
}
