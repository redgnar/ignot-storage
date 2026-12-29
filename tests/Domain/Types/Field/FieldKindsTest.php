<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\DecimalLimit;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\DateValue;
use App\Domain\Types\Value\IntegerValue;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\Source;
use Ingot\Tree\JsonNode;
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
        yield 'a text of one length' => [['kind' => 'text', 'max_length' => 5, 'min_length' => 5], TextField::class, ['minLength' => new TextMinLength(5)]];
        yield 'integers from zero' => [['kind' => 'integer', 'min' => 0], IntegerField::class, ['min' => new IntegerValue(0), 'max' => null]];
        yield 'one integer' => [['kind' => 'integer', 'min' => -5, 'max' => -5], IntegerField::class, ['min' => new IntegerValue(-5), 'max' => new IntegerValue(-5)]];
        yield 'the widest decimals' => [['kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => -999.99, 'max' => 999.99], DecimalField::class, ['min' => new DecimalLimit(-999.99), 'max' => new DecimalLimit(999.99)]];
        yield 'one day' => [['kind' => 'date', 'min' => '2026-12-31', 'max' => '2026-12-31'], DateField::class, ['min' => new DateValue('2026-12-31')]];
        yield 'one moment at two offsets' => [['kind' => 'datetime', 'min' => '2026-12-31T00:00:00+01:00', 'max' => '2026-12-30T23:00:00Z'], DateTimeField::class, ['min' => new DateTimeValue('2026-12-30T23:00:00Z')]];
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

    /** @param array<string, mixed> $members */
    #[DataProvider('ranges')]
    public function testBothEndsOfARangeBelongToIt(array $members, int|float|string $below, int|float|string $lowest, int|float|string $highest, int|float|string $above): void
    {
        // GIVEN
        $field = self::firstOf(self::parse([self::field($members)])->fields);
        $read = static function (int|float|string $value) use ($field): string {
            try {
                $field->read(JsonNode::of(Source::array([$value]))->get('/0'));

                return 'accepted';
            } catch (ValueNotValid $refusal) {
                return $refusal->getMessage();
            }
        };

        // THEN
        self::assertSame(['accepted', 'accepted'], [$read($lowest), $read($highest)]);
        self::assertMatchesRegularExpression('/is below the lowest|has fewer than/', $read($below));
        self::assertMatchesRegularExpression('/is above the highest|has more than/', $read($above));
    }

    /** @return iterable<string, array{array<string, mixed>, int|float|string, int|float|string, int|float|string, int|float|string}> */
    public static function ranges(): iterable
    {
        yield 'text' => [['kind' => 'text', 'min_length' => 2, 'max_length' => 3], 'ż', 'żó', 'żół', 'żółć'];
        yield 'integer' => [['kind' => 'integer', 'min' => -10, 'max' => 9], -11, -10, 9, 10];
        yield 'decimal' => [['kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => 0.1, 'max' => 10], 0.09, 0.1, 10, 10.01];
        yield 'date' => [['kind' => 'date', 'min' => '2020-01-01', 'max' => '2026-12-31'], '2019-12-31', '2020-01-01', '2026-12-31', '2027-01-01'];
        yield 'datetime' => [['kind' => 'datetime', 'min' => '2026-01-01T00:00:00+01:00', 'max' => '2026-12-31T00:00:00Z'], '2025-12-31T22:59:59Z', '2025-12-31T23:00:00Z', '2026-12-31T01:00:00+01:00', '2026-12-31T00:00:01Z'];
    }

    public function testARefusalNamesTheLimit(): void
    {
        // GIVEN
        $field = self::firstOf(self::parse([self::field(['kind' => 'integer', 'min' => 1])])->fields);

        // THEN
        $this->expectExceptionObject(new ValueNotValid('The value is below the lowest one allowed, which is 1.'));

        // WHEN
        $field->read(JsonNode::of(Source::json('0')));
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
        yield 'a text that cannot be long enough' => [['max_length' => 5, 'min_length' => 6], ['/fields/0/max_length definition.max_below_min']];
        yield 'a lowest length below zero' => [['min_length' => -1], ['/fields/0/min_length schema.minimum']];
        yield 'a lowest length above any text' => [['min_length' => 1_000_001], ['/fields/0/min_length schema.maximum']];
        yield 'integers the wrong way round' => [['kind' => 'integer', 'min' => 10, 'max' => 9], ['/fields/0/max definition.max_below_min']];
        yield 'limits that are no integers' => [['kind' => 'integer', 'min' => 1.5, 'max' => '2'], ['/fields/0/min schema.anyOf', '/fields/0/max schema.anyOf']];
        yield 'decimals the wrong way round, of different lengths' => [['kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => 10, 'max' => 9.5], ['/fields/0/max definition.max_below_min']];
        yield 'limits the decimal cannot have' => [['kind' => 'decimal', 'precision' => 5, 'scale' => 2, 'min' => 0.001, 'max' => 1000], ['/fields/0/min definition.limit_not_valid', '/fields/0/max definition.limit_not_valid']];
        yield 'a limit beside a wrong scale' => [['kind' => 'decimal', 'precision' => 2, 'scale' => 3, 'min' => 1], ['/fields/0/scale definition.scale_over_precision']];
        yield 'days the wrong way round' => [['kind' => 'date', 'min' => '2026-12-31', 'max' => '2026-12-30'], ['/fields/0/max definition.max_below_min']];
        yield 'a day that is not there' => [['kind' => 'date', 'max' => '2026-02-29'], ['/fields/0/max definition.limit_not_valid']];
        yield 'moments the wrong way round' => [['kind' => 'datetime', 'min' => '2026-12-31T00:00:00Z', 'max' => '2026-12-31T00:30:00+01:00'], ['/fields/0/max definition.max_below_min']];
        yield 'a moment without an offset' => [['kind' => 'datetime', 'min' => '2026-12-31T00:00:00'], ['/fields/0/min definition.limit_not_valid']];
        yield 'a range of answers' => [['kind' => 'boolean', 'min' => 1], ['/fields/0/min schema.additionalProperties']];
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
