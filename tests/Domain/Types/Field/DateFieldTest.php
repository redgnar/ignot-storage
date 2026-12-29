<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class DateFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'date';
    }

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an index' => [['filterable' => true]];
        yield 'the widest range' => [['min' => '0001-01-01', 'max' => '9999-12-31']];
        yield 'one day' => [['min' => '2026-12-31', 'max' => '2026-12-31']];
    }

    public static function refusedOptions(): iterable
    {
        yield 'limits the wrong way round' => [['min' => '2026-12-31', 'max' => '2026-12-30'], ['max definition.max_below_min']];
        yield 'limits that are no days' => [['min' => '2026-02-29', 'max' => 'tomorrow'], ['min definition.limit_not_valid', 'max definition.limit_not_valid']];
        yield 'a limit that is a number' => [['min' => 2026], ['min schema.anyOf']];
    }

    public static function values(): iterable
    {
        yield 'a leap day' => [[], '"2028-02-29"', '2028-02-29'];
        yield 'the first day' => [[], '"0001-01-01"', '0001-01-01'];
        yield 'the last day' => [[], '"9999-12-31"', '9999-12-31'];
        yield 'the lowest allowed' => [['min' => '2020-01-01', 'max' => '2026-12-31'], '"2020-01-01"', '2020-01-01'];
        yield 'the highest allowed' => [['min' => '2020-01-01', 'max' => '2026-12-31'], '"2026-12-31"', '2026-12-31'];
    }

    public static function refusedValues(): iterable
    {
        foreach (['2026-02-29', '2026-13-01', '0000-01-01', '2026-1-1', '02026-01-01', '2026-01-01 ', '2026-01-01\n', '2026-01-01T00:00:00Z', ''] as $date) {
            yield 'not a day: ' . $date => [[], '"' . $date . '"', 'a day of the calendar'];
        }

        yield 'below the range' => [['min' => '2020-01-01', 'max' => '2026-12-31'], '"2019-12-31"', 'below the lowest one allowed, which is 2020-01-01'];
        yield 'above the range' => [['min' => '2020-01-01', 'max' => '2026-12-31'], '"2027-01-01"', 'above the highest one allowed, which is 2026-12-31'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'a number' => ['20261231'];
    }
}
