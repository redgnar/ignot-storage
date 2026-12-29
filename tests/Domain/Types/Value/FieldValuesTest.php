<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\ChoiceOptions;
use App\Domain\Types\Field\DecimalPrecision;
use App\Domain\Types\Field\DecimalScale;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Value\ChoiceValue;
use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\DateValue;
use App\Domain\Types\Value\DecimalValue;
use App\Domain\Types\Value\ExternalAddressValue;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\TextValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldValuesTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testAValueHasOneWrittenForm(string $expected, FieldValue $value): void
    {
        self::assertSame($expected, $value->value);
    }

    /** @return iterable<array{string, FieldValue}> */
    public static function accepted(): iterable
    {
        yield 'the longest text' => ['żół', new TextValue('żół', new TextMinLength(2), new TextMaxLength(3))];
        yield 'an empty text' => ['', new TextValue('', new TextMinLength(), new TextMaxLength(3))];
        yield 'the shortest text' => ['żó', new TextValue('żó', new TextMinLength(2), new TextMaxLength(3))];
        yield 'an option' => ['b', self::choice('b')];

        yield 'every digit of the scale' => ['1.50', self::decimal(1.5, 5, 2)];
        yield 'no digits after the point' => ['12345', self::decimal(12345.0, 5, 0)];
        yield 'the highest number' => ['999.99', self::decimal(999.99, 5, 2)];
        yield 'the lowest number' => ['-999.99', self::decimal(-999.99, 5, 2)];
        yield 'fifteen digits' => ['1234567890123.45', self::decimal(1234567890123.45, 15, 2)];
        yield 'only digits after the point' => ['0.000000000000001', self::decimal(1.0e-15, 15, 15)];
        yield 'a negative zero' => ['0.0', self::decimal(-0.0, 2, 1)];

        yield 'a leap day' => ['2028-02-29', new DateValue('2028-02-29')];

        yield 'a moment in UTC' => ['2026-12-31T23:59:59Z', new DateTimeValue('2026-12-31T23:59:59Z')];
        yield 'an offset over midnight' => ['2027-01-01T04:29:59Z', new DateTimeValue('2026-12-31T23:59:59-04:30')];
        yield 'a fraction of zero' => ['2026-12-31T00:00:00Z', new DateTimeValue('2026-12-31T00:00:00.0000000000Z')];
        yield 'the first moment' => ['0001-01-01T00:00:00Z', new DateTimeValue('0001-01-01T01:00:00+01:00')];
        yield 'the last moment' => ['9999-12-31T23:59:59Z', new DateTimeValue('9999-12-31T22:59:59-01:00')];

        yield 'a host alone' => ['HTTPS://example.com', new ExternalAddressValue('HTTPS://example.com')];
        yield 'a path in any script' => ['http://example.com:80/ą?q=1#x', new ExternalAddressValue('http://example.com:80/ą?q=1#x')];
        yield 'a query without a path' => ['http://example.com?q', new ExternalAddressValue('http://example.com?q')];
        $longest = 'https://a/' . str_repeat('ą', 2038);
        yield 'the longest address' => [$longest, new ExternalAddressValue($longest)];
    }

    /** @param callable(): FieldValue $build */
    #[DataProvider('refused')]
    public function testWhatAFieldCannotHoldIsRefused(string $why, callable $build): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage($why);

        // WHEN
        $build();
    }

    /** @return iterable<array{string, callable(): FieldValue}> */
    public static function refused(): iterable
    {
        yield 'one character too many' => ['more than 3 characters', static fn() => new TextValue('żółć', new TextMinLength(2), new TextMaxLength(3))];
        yield 'one character too few' => ['fewer than 2 characters', static fn() => new TextValue('ż', new TextMinLength(2), new TextMaxLength(3))];
        yield 'a NUL' => ['NUL', static fn() => new TextValue("ab\0", new TextMinLength(2), new TextMaxLength(3))];
        yield 'another option' => ['not one of the options', static fn() => self::choice('c')];

        yield 'one digit too many after the point' => ['more than 2 digits after', static fn() => self::decimal(1.005, 5, 2)];
        yield 'one digit too many before the point' => ['more than 3 digits before', static fn() => self::decimal(1000.0, 5, 2)];
        yield 'one digit too many below zero' => ['more than 3 digits before', static fn() => self::decimal(-1000.0, 5, 2)];
        yield 'a number JSON can write and a float cannot' => ['digits after', static fn() => self::decimal(\INF, 5, 2)];

        foreach (['2026-02-29', '2026-13-01', '0000-01-01', '2026-1-1', '02026-01-01', '2026-01-01 ', "2026-01-01\n"] as $date) {
            yield 'date ' . $date => ['a day of the calendar', static fn() => new DateValue($date)];
        }

        foreach ([
            '2026-12-31T23:59:59', '2026-12-31', '2026-12-31 23:59:59Z', '2026-12-31T24:00:00Z', '2026-12-31T23:60:00Z',
            '2026-12-31T23:59:60Z', '2026-12-31T23:59:59.Z', '2026-12-31T23:59:59+24:00', '2026-12-31T23:59:59+01:60',
            ' 2026-12-31T23:59:59Z', "2026-12-31T23:59:59Z\n",
        ] as $moment) {
            yield 'moment ' . $moment => ['a date, a time and an offset', static fn() => new DateTimeValue($moment)];
        }

        yield 'a day that is not there' => ['a day of the calendar', static fn() => new DateTimeValue('2026-02-29T00:00:00Z')];
        yield 'a fraction of a second' => ['a fraction', static fn() => new DateTimeValue('2026-12-31T23:59:59.001Z')];
        yield 'before the first moment' => ['the years 1 to 9999', static fn() => new DateTimeValue('0001-01-01T00:59:59+01:00')];
        yield 'after the last moment' => ['the years 1 to 9999', static fn() => new DateTimeValue('9999-12-31T23:00:00-01:00')];

        foreach ([
            'example.com', 'ftp://example.com', 'javascript:alert(1)//http://a', 'https://', 'https:///path', 'https://a b', "https://a/\u{A0}",
            "https://a/\n", ' https://a', 'https://a/' . str_repeat('ą', 2039),
        ] as $address) {
            yield 'address ' . substr($address, 0, 30) => ['An address starts with', static fn() => new ExternalAddressValue($address)];
        }
    }

    private static function decimal(float $number, int $precision, int $scale): DecimalValue
    {
        return new DecimalValue($number, new DecimalPrecision($precision), new DecimalScale($scale));
    }

    private static function choice(string $option): ChoiceValue
    {
        return new ChoiceValue(new ChoiceOption($option), new ChoiceOptions(new ChoiceOption('a'), new ChoiceOption('b')));
    }
}
