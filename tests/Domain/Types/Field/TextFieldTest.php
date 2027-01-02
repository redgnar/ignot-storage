<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class TextFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'text';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'its limits by default' => [['max_length' => 1_000_000, 'min_length' => 0], []];
        yield 'the lowest limits' => [['max_length' => 1]];
        yield 'one length' => [['max_length' => 5, 'min_length' => 5]];
        yield 'the longest filterable text' => [['max_length' => 255, 'filterable' => true]];
        yield 'the longest searchable text' => [['max_length' => 255, 'searchable' => true]];
        yield 'a value in every object' => [['required' => true]];
    }

    public static function refusedOptions(): iterable
    {
        yield 'no length' => [['max_length' => 0], ['max_length schema.minimum']];
        yield 'too great a length' => [['max_length' => 1_000_001], ['max_length schema.maximum']];
        yield 'a lowest length below zero' => [['min_length' => -1], ['min_length schema.minimum']];
        yield 'too great a lowest length' => [['min_length' => 1_000_001], ['min_length schema.maximum']];
        yield 'lengths the wrong way round' => [['max_length' => 5, 'min_length' => 6], ['max_length definition.max_below_min']];
        yield 'an index over too long a text' => [['max_length' => 256, 'filterable' => true], ['max_length definition.too_long_to_filter']];
        yield 'an index without a length' => [['filterable' => true], ['max_length definition.too_long_to_filter']];
        yield 'a search in too long a text' => [['max_length' => 256, 'searchable' => true], ['max_length definition.too_long_to_search']];
        yield 'a search without a length' => [['searchable' => true], ['max_length definition.too_long_to_search']];
        yield 'a range' => [['min' => 1], ['min schema.additionalProperties']];
    }

    public static function values(): iterable
    {
        yield 'nothing in it' => [[], '""', ''];
        yield 'any character' => [[], '"żółć 😀\u0001\n "', "żółć 😀\u{1}\n "];
        yield 'the shortest' => [['min_length' => 2, 'max_length' => 3], '"żó"', 'żó'];
        yield 'the longest' => [['min_length' => 2, 'max_length' => 3], '"żół"', 'żół'];
    }

    public static function refusedValues(): iterable
    {
        yield 'one character too few' => [['min_length' => 2, 'max_length' => 3], '"ż"', 'fewer than 2 characters'];
        yield 'one character too many' => [['min_length' => 2, 'max_length' => 3], '"żółć"', 'more than 3 characters'];
        yield 'a character PostgreSQL cannot store' => [[], '"a\u0000"', 'NUL'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['1'];
        yield 'an answer' => ['true'];
        yield 'a list' => ['["a"]'];
        yield 'an object' => ['{}'];
    }
}
