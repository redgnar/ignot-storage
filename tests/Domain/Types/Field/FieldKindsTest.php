<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Field\TextMaxLength;
use App\Tests\Domain\Types\DefinitionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class FieldKindsTest extends DefinitionTestCase
{
    /**
     * @param array<string, mixed> $members
     * @param class-string<Field> $class
     * @param array<string, mixed> $expected
     */
    #[DataProvider('accepted')]
    public function testItAcceptsAFieldOfEveryKind(array $members, string $class, array $expected): void
    {
        // WHEN
        $field = self::firstOf(self::parse([self::field($members)])->fields);

        // THEN
        self::assertInstanceOf($class, $field);

        foreach ($expected as $member => $value) {
            self::assertEquals($value, get_object_vars($field)[$member]);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, class-string<Field>, array<string, mixed>}> */
    public static function accepted(): iterable
    {
        $filterable = ['filterable' => true];
        yield 'text without a length' => [['kind' => 'text'], TextField::class, ['maxLength' => new TextMaxLength(1_000_000), 'required' => false, 'filterable' => false]];
        yield 'the shortest text' => [['kind' => 'text', 'max_length' => 1], TextField::class, ['maxLength' => new TextMaxLength(1)]];
        yield 'the longest text' => [['kind' => 'text', 'max_length' => 1_000_000], TextField::class, ['maxLength' => new TextMaxLength(1_000_000)]];
        yield 'the longest filterable text' => [['kind' => 'text', 'max_length' => 255] + $filterable, TextField::class, ['maxLength' => new TextMaxLength(255), 'filterable' => true]];
        yield 'integer' => [['kind' => 'integer', 'required' => true] + $filterable, IntegerField::class, ['required' => true, 'filterable' => true]];
        yield 'the smallest decimal' => [['kind' => 'decimal', 'precision' => 1, 'scale' => 0] + $filterable, DecimalField::class, []];
        yield 'decimal with nothing before the point' => [['kind' => 'decimal', 'precision' => 15, 'scale' => 15], DecimalField::class, []];
        yield 'date' => [['kind' => 'date'] + $filterable, DateField::class, ['required' => false, 'filterable' => true]];
        yield 'datetime' => [['kind' => 'datetime'] + $filterable, DateTimeField::class, []];
        yield 'boolean' => [['kind' => 'boolean'] + $filterable, BooleanField::class, []];
        yield 'choice' => [['kind' => 'choice', 'options' => ['é', str_repeat('ż', 64)]] + $filterable, ChoiceField::class, []];
        yield 'choice with the most options' => [['kind' => 'choice', 'options' => array_map(strval(...), range(1, 200))], ChoiceField::class, []];
        yield 'external address' => [['kind' => 'external_address'], ExternalAddressField::class, []];
    }

    public function testADecimalKeepsItsPrecisionAndScale(): void
    {
        // WHEN
        $field = self::firstOf(self::parse([self::field(['kind' => 'decimal', 'precision' => 5, 'scale' => 2])])->fields);

        // THEN
        self::assertInstanceOf(DecimalField::class, $field);
        self::assertSame([5, 2], [$field->precision->value, $field->scale->value]);
    }

    public function testAChoiceKeepsItsOptionsInOrder(): void
    {
        // WHEN
        $field = self::firstOf(self::parse([self::field(['kind' => 'choice', 'options' => ['b', '1', 'a']])])->fields);

        // THEN
        self::assertInstanceOf(ChoiceField::class, $field);
        self::assertSame(['b', '1', 'a'], array_map(static fn(ChoiceOption $option): string => $option->value, iterator_to_array($field->options)));
    }

    public function testTheAcceptedCasesCoverEveryKind(): void
    {
        // GIVEN
        $covered = [];

        foreach (self::accepted() as [, $class]) {
            $covered[$class] = true;
        }

        // THEN
        self::assertSame([], array_diff_key(array_flip(Field::KINDS), $covered));
    }

    /**
     * @param array<string, mixed> $members
     * @param list<string> $expected
     */
    #[DataProvider('refused')]
    public function testItRefusesOptionsThatDoNotFitTheKind(array $members, array $expected): void
    {
        // WHEN / THEN
        self::assertRefused($expected, self::document(['fields' => [self::field($members)]]));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function refused(): iterable
    {
        yield 'text of no length' => [['max_length' => 0], ['/fields/0/max_length schema.minimum']];
        yield 'text too long' => [['max_length' => 1_000_001], ['/fields/0/max_length schema.maximum']];
        yield 'filterable text too long' => [['max_length' => 256, 'filterable' => true], ['/fields/0/max_length definition.too_long_to_filter']];
        yield 'filterable text without a length' => [['filterable' => true], ['/fields/0/max_length definition.too_long_to_filter']];
        yield 'an option of another kind' => [['kind' => 'integer', 'max_length' => 5], ['/fields/0/max_length schema.additionalProperties']];
        yield 'decimal without options' => [['kind' => 'decimal'], ['/fields/0/precision schema.required', '/fields/0/scale schema.required']];
        yield 'decimal below the limits' => [['kind' => 'decimal', 'precision' => 0, 'scale' => -1], ['/fields/0/precision schema.minimum', '/fields/0/scale schema.minimum']];
        yield 'decimal above the limits' => [['kind' => 'decimal', 'precision' => 16, 'scale' => 16], ['/fields/0/precision schema.maximum', '/fields/0/scale schema.maximum']];
        yield 'scale over precision' => [['kind' => 'decimal', 'precision' => 2, 'scale' => 3], ['/fields/0/scale definition.scale_over_precision']];
        yield 'choice without options' => [['kind' => 'choice'], ['/fields/0/options schema.required']];
        yield 'choice of nothing' => [['kind' => 'choice', 'options' => []], ['/fields/0/options schema.minItems']];
        yield 'too many options' => [['kind' => 'choice', 'options' => array_map(strval(...), range(0, 200))], ['/fields/0/options schema.maxItems']];
        yield 'the same option twice' => [['kind' => 'choice', 'options' => ['1', '01', '1']], ['/fields/0/options/2 definition.duplicate_option']];
        yield 'options that cannot be stored' => [
            ['kind' => 'choice', 'options' => ['a', '', str_repeat('ż', 65), "a\0", "a\n"]],
            ['/fields/0/options/1 definition.option_not_valid', '/fields/0/options/2 definition.option_not_valid', '/fields/0/options/3 definition.option_not_valid', '/fields/0/options/4 definition.option_not_valid'],
        ];
    }
}
