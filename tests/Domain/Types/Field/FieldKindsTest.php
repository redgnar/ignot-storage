<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Field\Field;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Domain\Types\DefinitionTestCase;

/** Fields of every kind in one definition. */
final class FieldKindsTest extends DefinitionTestCase
{
    public function testOneTypeCanHaveThemAll(): void
    {
        // GIVEN
        $fields = [
            self::field(['name' => 'a', 'kind' => 'text', 'max_length' => 10, 'min_length' => 1, 'required' => true, 'filterable' => true]),
            self::field(['name' => 'b', 'kind' => 'integer', 'min' => 0]),
            self::field(['name' => 'c', 'kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => 0.01, 'max' => 100]),
            self::field(['name' => 'd', 'kind' => 'date', 'max' => '2026-12-31']),
            self::field(['name' => 'e', 'kind' => 'datetime', 'min' => '2020-01-01T00:00:00+02:00']),
            self::field(['name' => 'f', 'kind' => 'boolean']),
            self::field(['name' => 'g', 'kind' => 'choice', 'options' => ['01', '1']]),
            self::field(['name' => 'h', 'kind' => 'external_address']),
            self::field(['name' => 'r', 'kind' => 'reference', 'to' => 'order']),
            self::field(['name' => 's', 'kind' => 'file', 'media_types' => ['image/png'], 'max_size' => 5]),
            self::field(['name' => 'i', 'kind' => 'structure', 'fields' => [self::field([])]]),
            self::field(['name' => 'j', 'kind' => 'list', 'of' => ['kind' => 'date']]),
        ];
        $parser = new TypeDefinitionParser();

        // WHEN
        $definition = self::parse($fields);

        // THEN
        self::assertSame(array_values(Field::KINDS), array_map(static fn(Field $field): string => $field::class, iterator_to_array($definition->fields)));
        self::assertTrue($parser->parse($parser->write($definition))->equals($definition));
    }

    public function testEveryFindingIsAtItsOwnField(): void
    {
        self::assertRefused([
            '/fields/0/max_length definition.max_below_min',
            '/fields/1/max definition.max_below_min',
            '/fields/2/scale definition.scale_over_precision',
            '/fields/3/min definition.limit_not_valid',
            '/fields/4/max definition.limit_not_valid',
            '/fields/6/options/1 definition.duplicate_option',
            '/fields/7/filterable definition.not_filterable',
        ], self::document(['fields' => [
            self::field(['name' => 'a', 'kind' => 'text', 'max_length' => 1, 'min_length' => 2]),
            self::field(['name' => 'b', 'kind' => 'integer', 'min' => 1, 'max' => 0]),
            self::field(['name' => 'c', 'kind' => 'decimal', 'precision' => 1, 'scale' => 2]),
            self::field(['name' => 'd', 'kind' => 'date', 'min' => '2026-02-30']),
            self::field(['name' => 'e', 'kind' => 'datetime', 'max' => '2026-02-30']),
            self::field(['name' => 'f', 'kind' => 'boolean']),
            self::field(['name' => 'g', 'kind' => 'choice', 'options' => ['a', 'a']]),
            self::field(['name' => 'h', 'kind' => 'external_address', 'filterable' => true]),
        ]]));
    }

    public function testEveryKindHasATestOfItsOwn(): void
    {
        foreach (Field::KINDS as $name => $kind) {
            $test = __NAMESPACE__ . '\\' . new \ReflectionClass($kind)->getShortName() . 'Test';
            self::assertTrue(is_subclass_of($test, isset(Field::SIMPLE_KINDS[$name]) ? FieldTestCase::class : DefinitionTestCase::class), $test);
        }
    }
}
