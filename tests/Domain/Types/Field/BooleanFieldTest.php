<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class BooleanFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'boolean';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an index' => [['filterable' => true]];
    }

    public static function refusedOptions(): iterable
    {
        yield 'a range' => [['min' => 0], ['min schema.additionalProperties']];
    }

    public static function values(): iterable
    {
        yield 'yes' => [[], 'true', true];
        yield 'no' => [[], 'false', false];
    }

    /** Every answer is allowed. */
    public static function refusedValues(): iterable
    {
        return [];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['1'];
        yield 'a text' => ['"true"'];
    }
}
