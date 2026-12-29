<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Field;

final class DateTimeFieldTest extends FieldTestCase
{
    protected static function kind(): string
    {
        return 'datetime';
    }

    private const array YEAR = ['min' => '2026-01-01T00:00:00+01:00', 'max' => '2026-12-31T00:00:00Z'];

    public static function options(): iterable
    {
        yield 'nothing' => [[]];
        yield 'an index' => [['filterable' => true]];
        yield 'a range in UTC' => [['min' => '2026-01-01T00:00:00Z', 'max' => '2026-12-31T00:00:00Z']];
        yield 'one moment at two offsets' => [
            ['min' => '2026-12-31T00:00:00+01:00', 'max' => '2026-12-30T23:00:00.000Z'],
            ['min' => '2026-12-30T23:00:00Z', 'max' => '2026-12-30T23:00:00Z'],
        ];
    }

    public static function refusedOptions(): iterable
    {
        // As texts they would be the right way round.
        yield 'limits the wrong way round' => [['min' => '2026-12-31T00:00:00Z', 'max' => '2026-12-31T00:30:00+01:00'], ['max definition.max_below_min']];
        yield 'limits that are no moments' => [['min' => '2026-12-31T00:00:00', 'max' => '2026-12-31'], ['min definition.limit_not_valid', 'max definition.limit_not_valid']];
        yield 'a limit that is a number' => [['min' => 0], ['min schema.anyOf']];
    }

    public static function values(): iterable
    {
        yield 'UTC' => [[], '"2026-12-31T23:59:59Z"', '2026-12-31T23:59:59Z'];
        yield 'an offset over midnight' => [[], '"2026-12-31T23:59:59-04:30"', '2027-01-01T04:29:59Z'];
        yield 'a fraction of zero' => [[], '"2026-12-31T00:00:00.0000000000Z"', '2026-12-31T00:00:00Z'];
        yield 'the first moment' => [[], '"0001-01-01T01:00:00+01:00"', '0001-01-01T00:00:00Z'];
        yield 'the last moment' => [[], '"9999-12-31T22:59:59-01:00"', '9999-12-31T23:59:59Z'];
        yield 'the lowest allowed' => [self::YEAR, '"2025-12-31T23:00:00Z"', '2025-12-31T23:00:00Z'];
        yield 'the highest allowed' => [self::YEAR, '"2026-12-31T01:00:00+01:00"', '2026-12-31T00:00:00Z'];
    }

    public static function refusedValues(): iterable
    {
        foreach ([
            '2026-12-31T23:59:59', '2026-12-31', '2026-12-31 23:59:59Z', '2026-12-31T24:00:00Z', '2026-12-31T23:60:00Z',
            '2026-12-31T23:59:60Z', '2026-12-31T23:59:59.Z', '2026-12-31T23:59:59+24:00', '2026-12-31T23:59:59+01:60',
            ' 2026-12-31T23:59:59Z', '2026-12-31T23:59:59Z\n',
        ] as $moment) {
            yield 'not a moment: ' . $moment => [[], '"' . $moment . '"', 'a date, a time and an offset'];
        }

        yield 'a day that is not there' => [[], '"2026-02-29T00:00:00Z"', 'a day of the calendar'];
        yield 'a fraction of a second' => [[], '"2026-12-31T23:59:59.001Z"', 'a fraction'];
        yield 'before the first moment' => [[], '"0001-01-01T00:59:59+01:00"', 'the years 1 to 9999'];
        yield 'after the last moment' => [[], '"9999-12-31T23:00:00-01:00"', 'the years 1 to 9999'];
        yield 'below the range' => [self::YEAR, '"2025-12-31T22:59:59Z"', 'below the lowest one allowed, which is 2025-12-31T23:00:00Z'];
        yield 'above the range' => [self::YEAR, '"2026-12-31T00:00:01Z"', 'above the highest one allowed, which is 2026-12-31T00:00:00Z'];
    }

    public static function valuesOfAnotherType(): iterable
    {
        yield 'seconds since 1970' => ['1798761599'];
    }
}
