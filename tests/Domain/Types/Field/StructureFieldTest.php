<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Domain\Types\DefinitionTestCase;

final class StructureFieldTest extends DefinitionTestCase
{
    public function testItIsWrittenBackAsItWasDefined(): void
    {
        // GIVEN
        $structure = self::structure([
            self::field(['name' => 'city', 'max_length' => 50, 'filterable' => true, 'required' => true]),
            self::field(['name' => 'floor', 'kind' => 'integer', 'min' => 0]),
        ], ['required' => true]);
        $parser = new TypeDefinitionParser();

        // WHEN
        $document = json_decode($parser->write(self::parse([$structure])), flags: \JSON_THROW_ON_ERROR);

        // THEN
        self::assertInstanceOf(\stdClass::class, $document);
        self::assertEquals([$structure], $document->fields);
    }

    public function testEveryFindingIsAtItsOwnPlace(): void
    {
        self::assertRefused([
            '/fields/0/fields/0/name schema.pattern',
            '/fields/0/fields/1/kind definition.unknown_kind',
            '/fields/0/fields/2 schema.type',
            '/fields/0/filterable schema.additionalProperties',
            '/fields/1/fields schema.minItems',
            '/fields/2/fields schema.required',
        ], self::document(['fields' => [
            self::structure([self::field(['name' => 'X']), self::structure([self::field([])]), 1], ['filterable' => true]),
            self::structure([]),
            self::field(['kind' => 'structure']),
        ]]));
        self::assertRefused([
            '/fields/0/fields/1/name definition.duplicate_name',
            '/fields/0/fields/2/name definition.reserved_name',
            '/fields/0/fields/3/max_length definition.max_below_min',
        ], self::document(['fields' => [self::structure([
            self::field(['name' => 'a']),
            self::field(['name' => 'a']),
            self::field(['name' => 'id']),
            self::field(['name' => 'b', 'max_length' => 1, 'min_length' => 2]),
        ])]]));
    }

    public function testAFieldOfItMayHaveTheNameOfAnother(): void
    {
        // WHEN
        $definition = self::parse([self::field(['name' => 'city']), self::structure([self::field(['name' => 'city']), self::field(['name' => 'address'])])]);

        // THEN
        self::assertCount(2, $definition->fields);
    }

    public function testItsFieldsHaveTheirOwnLimits(): void
    {
        // GIVEN
        $filterable = static fn(int $count): array => array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'kind' => 'integer', 'filterable' => true]), range(1, $count));
        $texts = static fn(int $last): array => [...array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'max_length' => 255, 'filterable' => true]), range(1, 5)), self::field(['name' => 'f', 'max_length' => $last, 'filterable' => true])];

        // THEN
        self::assertCount(33, self::parse([...$filterable(32), self::structure($filterable(32))])->fields);
        self::assertCount(7, self::parse([...$texts(225), self::structure($texts(225))])->fields);
        self::assertRefused(['/fields/0/fields/32/filterable definition.too_many_filterable'], self::document(['fields' => [self::structure($filterable(33))]]));
        self::assertRefused(['/fields/0/fields definition.too_much_filterable_text'], self::document(['fields' => [self::structure($texts(226))]]));
    }

    public function testATypeHasAtMostTen(): void
    {
        // GIVEN
        $structures = static fn(int $count): array => array_map(static fn(int $number): \stdClass => self::structure([self::field([])], ['name' => 's' . $number]), range(1, $count));

        // THEN
        self::assertCount(10, self::parse($structures(10))->fields);
        self::assertRefused(['/fields/10/kind definition.too_many_structures'], self::document(['fields' => $structures(12)]));
    }

    public function testMoreThanTenAreNoFields(): void
    {
        // GIVEN
        $structures = [];

        foreach (range(1, 11) as $number) {
            $structures[] = self::firstOf(self::parse([self::structure([self::field([])], ['name' => 's' . $number])])->fields);
        }

        self::assertCount(10, new Fields(...\array_slice($structures, 1)));

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new Fields(...$structures);
    }

    public function testItHoldsNoOtherStructure(): void
    {
        // GIVEN
        $structure = self::firstOf(self::parse([self::structure([self::field([])])])->fields);
        $simple = self::firstOf(self::parse([self::field([])])->fields);

        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new StructureField($structure->name, $structure->classification, $structure->description, new Fields($simple, self::firstOf(self::parse([self::structure([self::field([])], ['name' => 'other'])])->fields)));
    }

    /**
     * @param list<mixed> $fields
     * @param array<string, mixed> $members
     */
    private static function structure(array $fields, array $members = []): \stdClass
    {
        return self::field($members + ['name' => 'address', 'kind' => 'structure', 'fields' => $fields]);
    }
}
