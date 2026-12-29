<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class DecimalFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'decimal';
    }

    private const array FIVE_AND_TWO = ['precision' => 5, 'scale' => 2];

    public static function options(): iterable
    {
        yield 'a precision and a scale' => [self::FIVE_AND_TWO];
        yield 'the smallest' => [['precision' => 1, 'scale' => 0]];
        yield 'nothing before the point' => [['precision' => 15, 'scale' => 15]];
        yield 'an index' => [['filterable' => true] + self::FIVE_AND_TWO];
        yield 'the widest range' => [['min' => -999.99, 'max' => 999.99] + self::FIVE_AND_TWO];
        yield 'one value' => [['min' => 0.5, 'max' => 0.5] + self::FIVE_AND_TWO];
        yield 'a negative zero' => [['min' => -0.0] + self::FIVE_AND_TWO, ['min' => 0] + self::FIVE_AND_TWO];
    }

    public static function refusedOptions(): iterable
    {
        yield 'nothing' => [[], ['precision schema.required', 'scale schema.required']];
        yield 'numbers below the limits' => [['precision' => 0, 'scale' => -1], ['precision schema.minimum', 'scale schema.minimum']];
        yield 'numbers above the limits' => [['precision' => 16, 'scale' => 16], ['precision schema.maximum', 'scale schema.maximum']];
        yield 'a scale over the precision, whatever the limits' => [['precision' => 2, 'scale' => 3, 'min' => 1], ['scale definition.scale_over_precision']];
        // As texts they would be the right way round.
        yield 'limits the wrong way round' => [['min' => 10, 'max' => 9.5] + self::FIVE_AND_TWO, ['max definition.max_below_min']];
        yield 'limits it cannot have as values' => [['min' => 0.001, 'max' => 1000] + self::FIVE_AND_TWO, ['min definition.limit_not_valid', 'max definition.limit_not_valid']];
        yield 'a limit that is a text' => [['min' => '1'] + self::FIVE_AND_TWO, ['min schema.anyOf']];
    }

    public static function values(): iterable
    {
        yield 'every digit of the scale' => [self::FIVE_AND_TWO, '1.5', '1.50'];
        yield 'zeros at the end' => [self::FIVE_AND_TWO, '1.5000', '1.50'];
        yield 'an exponent' => [self::FIVE_AND_TWO, '15e-1', '1.50'];
        yield 'an integer' => [self::FIVE_AND_TWO, '7', '7.00'];
        yield 'no digits after the point' => [['precision' => 5, 'scale' => 0], '12345', '12345'];
        yield 'the highest number' => [self::FIVE_AND_TWO, '999.99', '999.99'];
        yield 'the lowest number' => [self::FIVE_AND_TWO, '-999.99', '-999.99'];
        yield 'fifteen digits' => [['precision' => 15, 'scale' => 2], '1234567890123.45', '1234567890123.45'];
        yield 'only digits after the point' => [['precision' => 15, 'scale' => 15], '0.000000000000001', '0.000000000000001'];
        yield 'a negative zero' => [self::FIVE_AND_TWO, '-0.0', '0.00'];
        yield 'the lowest allowed' => [['min' => 0.1, 'max' => 10] + self::FIVE_AND_TWO, '0.1', '0.10'];
        yield 'the highest allowed' => [['min' => 0.1, 'max' => 10] + self::FIVE_AND_TWO, '10', '10.00'];
    }

    public static function refusedValues(): iterable
    {
        yield 'one digit too many after the point' => [self::FIVE_AND_TWO, '1.005', 'more than 2 digits after'];
        yield 'one digit too many before the point' => [self::FIVE_AND_TWO, '1000', 'more than 3 digits before'];
        yield 'one digit too many below zero' => [self::FIVE_AND_TWO, '-1000', 'more than 3 digits before'];
        yield 'a number no float can hold' => [self::FIVE_AND_TWO, '1e999', 'digits after'];
        yield 'below the range' => [['min' => 0.1, 'max' => 10] + self::FIVE_AND_TWO, '0.09', 'below the lowest one allowed, which is 0.10'];
        yield 'above the range' => [['min' => 0.1, 'max' => 10] + self::FIVE_AND_TWO, '10.01', 'above the highest one allowed, which is 10.00'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a text' => ['"1.5"'];
        yield 'an answer' => ['true'];
    }
}
