<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class IntegerFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'integer';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an index' => [['filterable' => true]];
        yield 'a lowest value' => [['min' => 0]];
        yield 'a highest value' => [['max' => -1]];
        yield 'one value' => [['min' => -5, 'max' => -5]];
        yield 'the widest range' => [['min' => \PHP_INT_MIN, 'max' => \PHP_INT_MAX]];
        yield 'no limits, said aloud' => [['min' => null, 'max' => null], []];
    }

    public static function refusedOptions(): iterable
    {
        yield 'limits the wrong way round' => [['min' => 10, 'max' => 9], ['max definition.max_below_min']];
        yield 'limits that are no integers' => [['min' => 1.5, 'max' => '2'], ['min schema.anyOf', 'max schema.anyOf']];
        yield 'a limit beyond 64 bits' => [['max' => 1e30], ['max mapping.type']];
        yield 'a length' => [['max_length' => 5], ['max_length schema.additionalProperties']];
    }

    public static function values(): iterable
    {
        yield 'zero' => [[], '0', 0];
        yield 'the lowest there is' => [[], '-9223372036854775808', \PHP_INT_MIN];
        yield 'the highest there is' => [[], '9223372036854775807', \PHP_INT_MAX];
        yield 'the lowest allowed' => [['min' => -10, 'max' => 9], '-10', -10];
        yield 'the highest allowed' => [['min' => -10, 'max' => 9], '9', 9];
    }

    public static function refusedValues(): iterable
    {
        yield 'below the range' => [['min' => -10, 'max' => 9], '-11', 'The value is below the lowest one allowed, which is -10.'];
        yield 'above the range' => [['min' => -10, 'max' => 9], '10', 'The value is above the highest one allowed, which is 9.'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a fraction' => ['1.5'];
        yield 'a point' => ['1.0'];
        yield 'more than 64 bits' => ['9223372036854775808'];
        yield 'a text' => ['"1"'];
        yield 'an answer' => ['true'];
    }
}
