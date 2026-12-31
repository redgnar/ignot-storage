<?php

declare(strict_types=1);

namespace App\Tests\Application\Migrations\Formula;

use App\Application\Migrations\Formula\FormulaCheck;
use App\Domain\Migrations\ComputingCost;
use App\Domain\Migrations\MigrationPlan;
use App\Tests\Domain\Migrations\MigrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** @phpstan-import-type Described from MigrationTestCase */
final class FormulaTest extends MigrationTestCase
{
    private const string OBJECT = '{"a":"Żółw","b":" x ","n":7,"m":0,"d":2.5,"yes":true,"no":false,"on":"2026-12-31","at":"2026-12-31T10:00:00Z","c":"x","p":{"x":"in"},"rows":[{"x":"1"},{"x":"2"}]}';

    #[DataProvider('texts')]
    #[DataProvider('numbers')]
    #[DataProvider('answers')]
    #[DataProvider('dates')]
    public function testAValueIsComputed(string $kind, string $formula, string|int|float|bool|null $expected): void
    {
        self::assertSame($expected, self::compute($kind, $formula, self::OBJECT));
    }

    /** @return iterable<array{string, string, ?string}> */
    public static function texts(): iterable
    {
        $values = [
            '"x"' => 'x', "'a\\\\b\\n\\'c'" => "a\\b\n'c", 'old.a' => 'Żółw', 'old.a ~ old.b' => 'Żółw x ', 'old.p.x' => 'in', 'old.c' => 'x', 'null' => null,
            'old.none' => null, 'old.none ~ "x"' => null, '(old.none ?? "") ~ "x"' => 'x', 'old.none ?? old.a' => 'Żółw', 'old.none ?? null' => null,
            'lower(old.a)' => 'żółw', 'upper(old.a)' => 'ŻÓŁW', 'trim(old.b)' => 'x', "trim('\u{A0}x\u{3000}')" => 'x', 'lower(old.none)' => null,
            'substring(old.a, 1, 2)' => 'ół', 'substring(old.a, -1, 5)' => 'w', 'substring(old.a, 9, 1)' => '', 'substring(old.a, 0, -1)' => 'Żół', 'substring(old.a, 0, 4.0)' => 'Żółw',
            'replace(old.a, "ół", "o")' => 'Żow', 'replace("aaa", "a", "")' => '', 'replace("a.b", ".", "$0")' => 'a$0b', 'replace("x", "xy", "")' => 'x',
            'old.n ~ ""' => '7', 'old.d ~ ""' => '2.50', '(old.d * 1) ~ ""' => '2.5', 'old.yes ~ "," ~ old.no' => 'true,false', '0.00001 ~ ""' => '0.00001', '100000000000000.5 ~ ""' => '100000000000000', '-0.0 ~ ""' => '0',
            '(0.1 + 0.2) ~ ""' => '0.3', 'round(10 / 4, 0) ~ ""' => '3', '(10 / 4) ~ ""' => '2.5', '(-1 / 3) ~ ""' => '-0.333333333333333', 'old.on ~ ""' => '2026-12-31', 'old.at ~ ""' => '2026-12-31T10:00:00Z',
            'old.yes ? "a" : "b"' => 'a', 'old.no ? "a" : "b"' => 'b', 'old.unknown ? "a" : "b"' => null, 'old.n > 5 ? old.a : null' => 'Żółw', 'old.n > 7 ? old.a : null' => null,
        ];

        foreach ($values as $formula => $expected) {
            yield ['text', $formula, $expected];
        }
    }

    /** @return iterable<array{string, string, int|float|null}> */
    public static function numbers(): iterable
    {
        $values = [
            'old.n' => 7.0, 'old.n + 1' => 8.0, 'old.n - 10' => -3.0, 'old.n * old.d' => 17.5, 'old.n / 2' => 3.5, '-old.d' => -2.5, '1 + 2 * 3' => 7.0, '(1 + 2) * 3' => 9.0,
            '0.1 + 0.2' => 0.3, '1.1 * 3' => 3.3, 'old.none_n + 1' => null, 'old.none_n ?? 0' => 0.0,
            'length(old.a)' => 4.0, 'number("12.50")' => 12.5, 'number("-3")' => -3.0,
            'round(2.345, 2)' => 2.35, 'round(-2.5, 0)' => -3.0, 'round(2.44, 1)' => 2.4, 'round(-1.005, 2)' => -1.01, 'round(1255, -1)' => 1260.0,
        ];

        foreach ($values as $formula => $expected) {
            yield ['decimal', $formula, $expected];
        }

        yield ['integer', 'old.n', 7];
        yield ['integer', 'old.n * 2 / 7', 2];
        yield ['integer', 'round(old.d, 0)', 3];
        yield ['integer', '9007199254740993', 9_007_199_254_740_993];
    }

    /** @return iterable<array{string, string, ?bool}> */
    public static function answers(): iterable
    {
        $values = [
            'old.yes' => true, 'not old.yes' => false, '!old.no' => true, 'not old.unknown' => null, 'true' => true,
            'old.yes and old.no' => false, 'old.yes && old.yes' => true, 'old.no or old.yes' => true, 'old.no || old.no' => false,
            'old.no and old.unknown' => false, 'old.unknown and old.no' => false, 'old.yes and old.unknown' => null, 'old.unknown and old.yes' => null,
            'old.yes or old.unknown' => true, 'old.unknown or old.yes' => true, 'old.no or old.unknown' => null, 'old.unknown or old.no' => null,
            // Without a decision by the left side, the right one is not even computed.
            'old.no and 1 / 0 == 1' => false, 'old.yes or 1 / 0 == 1' => true,
            'old.a == "Żółw"' => true, 'old.a == "żółw"' => false, 'old.a != "x"' => true, 'old.none == "x"' => null, 'old.none == null' => true, 'null != old.a' => true, 'null == null' => true, 'old.none != null' => false,
            '"1" == "1.0"' => false, 'old.n == 7.0' => true, 'old.n < 7' => false, 'old.n <= 7' => true, 'old.n > 6' => true, 'old.n >= 8' => false, 'old.n >= 7' => true, 'old.n < old.none_n' => null,
            'old.yes == true' => true, 'old.yes != old.no' => true,
            'old.on == "2026-12-31"' => true, '"2026-01-01" < old.on' => true, 'old.on >= "2027-01-01"' => false, 'old.at == "2026-12-31T11:00:00+01:00"' => true, 'old.at < "2026-12-31T10:00:00Z"' => false,
        ];

        foreach ($values as $formula => $expected) {
            yield ['boolean', $formula, $expected];
        }
    }

    /** @return iterable<array{string, string, ?string}> */
    public static function dates(): iterable
    {
        yield ['date', 'old.on', '2026-12-31'];
        yield ['date', '"2026-01-02"', '2026-01-02'];
        yield ['date', 'substring(old.at ~ "", 0, 10)', '2026-12-31'];
        yield ['date', 'old.yes ? old.on : null', '2026-12-31'];
        yield ['datetime', 'old.at', '2026-12-31T10:00:00Z'];
        yield ['datetime', 'old.on ~ "T00:00:00+01:00"', '2026-12-30T23:00:00Z'];
    }

    #[TestWith(['text', 'replace(old.a, "", "x")', 'An empty text cannot be replaced.'])]
    #[TestWith(['text', 'substring(old.a, 0, 1.5)', 'A position, a length or a number of digits is not a whole number that can be used.'])]
    #[TestWith(['text', 'substring(old.a, 1000000000000000000000, 1)', 'A position, a length or a number of digits is not a whole number that can be used.'])]
    #[TestWith(['text', 'substring(old.a, 9223372036854775807.0, 1)', 'A position, a length or a number of digits is not a whole number that can be used.'])]
    #[TestWith(['text', 'substring(old.a, 0, 9223372036854775807.0)', 'A position, a length or a number of digits is not a whole number that can be used.'])]
    #[TestWith(['integer', 'old.n / old.m', 'A number is divided by zero.'])]
    #[TestWith(['integer', 'old.n / (0.1 - 0.1)', 'A number is divided by zero.'])]
    #[TestWith(['integer', 'number(old.a)', 'A text is not a number, written like 12 or 12.5, of up to 15 digits.'])]
    #[TestWith(['integer', 'number(" 1")', 'A text is not a number, written like 12 or 12.5, of up to 15 digits.'])]
    #[TestWith(['integer', '9223372036854775807 + 1', 'A computed number is too large.'])]
    #[TestWith(['integer', '1000000000.5 * 1000000', 'A computed number is too large.'])]
    #[TestWith(['integer', 'round(old.d, 16)', 'A position, a length or a number of digits is not a whole number that can be used.'])]
    public function testWhatCannotBeComputedIsSaid(string $kind, string $formula, string $message): void
    {
        self::assertSame($message, self::compute($kind, $formula, self::OBJECT));
    }

    /** @param list<string> $messages */
    #[DataProvider('refused')]
    public function testOnlyWhatIsInTheLanguageIsAccepted(string $formula, array $messages): void
    {
        self::assertSame(implode("\n", $messages), self::refusalOf('text', $formula));
    }

    /** @return iterable<array{string, list<string>}> */
    public static function refused(): iterable
    {
        $language = 'A formula is made of fields such as old.title, values, the operators ~ + - * / == != < <= > >= and or not ?? and "? :", and the functions.';
        $functions = 'The functions are: length, lower, number, replace, round, substring, trim, upper.';

        foreach (['a', 'old', 'new.a', 'this.a', 'old["a"]', 'old?.a', 'old.a()', 'old.a.b()', 'old.p.x.y()', 'old[old.a]', '["x"]', '{"a": 1}', '1..5', '1 in [1]', 'old.a matches "/x/"', 'old.a contains "x"', 'old.a starts with "x"', '2 ** 9', '7 % 2', '1 | 2', '1 & 2', '1 ^ 2', '1 << 9', '~1', '+1', '1 === 1', '1 !== 1', 'true xor true'] as $formula) {
            yield [$formula, [$language]];
        }

        foreach (['constant("PHP_VERSION")', 'enum("x")', 'phpinfo()', 'system("ls")', 'min(1, 2)', 'LOWER("x")', 'strtolower("x")'] as $formula) {
            yield [$formula, [$functions]];
        }

        yield ['old.x', ['The former definition has no field "x".']];
        yield ['old.p.x.y', ['The former definition has no field "p.x.y".']];
        yield ['old.A ~ old.x ~ old.x', ['The former definition has no field "A".', 'The former definition has no field "x".']];
        yield ['old.p', ['"p" is not a field with one value to compute with.']];
        yield ['old.f', ['"f" is not a field with one value to compute with.']];
        yield ['old.rows', ['"rows" is not a field with one value to compute with.']];
        yield ['old.rows.x', ['"rows.x" has a value in every entry of its list. Only a field of the same list can be computed from it.']];
        yield ['old.n', ['It makes a number, and the field takes a text.']];
        yield ['0.1 + 0.2 ~ ""', ['There is a text where a number belongs.']];
        yield ['old.n + old.a', ['There is a text where a number belongs.']];
        yield ['old.a + 1 ~ old.x', ['The former definition has no field "x".', 'There is a text where a number belongs.']];
        yield ['lower(1)', ['There is a number where a text belongs.']];
        yield ['lower(null)', ['There is null where a text belongs.']];
        yield ['lower("a", "b")', ['"lower" takes 1 value(s).']];
        yield ['not old.a', ['There is a text where true or false belongs.']];
        yield ['-old.a', ['There is a text where a number belongs.']];
        yield ['old.a and old.n', ['There is a text where true or false belongs.', 'There is a number where true or false belongs.']];
        yield ['old.a ?: "x"', ['There is no "?:". Use "??" for a value that is not there.']];
        yield ['old.a ? "x" : "y"', ['Before "?" comes something that is true or false.']];
        yield ['old.yes ? "x" : 1', ['It would be a text or a number. Both have to be of one kind.']];
        yield ['old.a ?? 1', ['It would be a text or a number. Both have to be of one kind.']];
        yield ['old.a == 1', ['"==" does not compare a text with a number.']];
        yield ['old.a < "x"', ['"<" does not compare a text with a text.']];
        yield ['old.yes > old.no', ['">" does not compare true or false with true or false.']];
        yield ['old.n < null', ['Only "==" and "!=" compare with null.']];
        yield ['old.on < old.at', ['"<" does not compare a date with a moment.']];
        yield ['old.on == "31.12.2026"', ['A date is a day of the calendar, written like 2026-12-31.']];
        yield ['1e999 ~ ""', ['A number is too large.']];
        yield ['"\u017c"', ['In a text, "\\" comes before a quote, another "\\", or one of the letters b, f, n, r, t. Any other character is written as it is.']];
    }

    /** @param non-empty-string $beginning */
    #[TestWith(['old.a ~', 'Unexpected token "end of expression"'])]
    #[TestWith(['"x', 'Unexpected character """'])]
    #[TestWith(['old.a; old.b', 'Unexpected character ";"'])]
    #[TestWith(['"x".a', 'Unexpected token "punctuation"'])]
    public function testWhatIsNotAnExpressionIsRefused(string $formula, string $beginning): void
    {
        self::assertStringStartsWith($beginning, self::refusalOf('text', $formula));
    }

    #[TestWith(['integer', 'old.on', 'It makes a date, and the field takes a number.'])]
    #[TestWith(['date', 'old.at', 'It makes a moment, and the field takes a date.'])]
    #[TestWith(['datetime', 'old.on', 'It makes a date, and the field takes a moment.'])]
    #[TestWith(['boolean', '"true"', 'It makes a text, and the field takes true or false.'])]
    public function testTheKindHasToBeTheOneOfTheField(string $kind, string $formula, string $message): void
    {
        self::assertSame($message, self::refusalOf($kind, $formula));
    }

    public function testAFormulaHasALimitedSize(): void
    {
        // GIVEN
        $sum = static fn(int $values): string => implode('+', array_fill(0, $values, '1'));
        $nested = static fn(int $depth): string => str_repeat('-(', $depth - 1) . '1' . str_repeat(')', $depth - 1);
        $message = 'A formula has at most 100 parts, and at most 20 inside each other.';

        // WHEN
        $most = '-1+' . implode('+', array_fill(0, 7, '(' . $sum(7) . ')'));

        // THEN
        self::assertSame(48, self::compute('integer', $most, self::OBJECT));
        self::assertSame($message, self::refusalOf('integer', '-' . $most));
        self::assertSame(-1, self::compute('integer', $nested(FormulaCheck::MAX_DEPTH), self::OBJECT));
        self::assertSame($message, self::refusalOf('integer', $nested(FormulaCheck::MAX_DEPTH + 1)));
    }

    public function testAnObjectCostsOnlySoMuch(): void
    {
        // GIVEN
        $text = ['kind' => 'text', 'max_length' => 1_000_000];
        $rows = ['kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => ['x' => self::TEXT]]];
        $made = ['kind' => 'list', 'max_items' => 1000, 'of' => ['kind' => 'structure', 'fields' => ['x' => self::TEXT, 'y' => $text]]];
        $plan = self::plan(['a' => $text, 'rows' => $rows], ['a' => $text, 'rows' => $made], [['set' => ['field' => 'rows.y', 'value' => 'old.rows.x == "1" ? replace(old.a, "a", "bcdefghijk") : "c"']]]);
        $object = static fn(int $length, int $entries): string => json_encode(['a' => str_repeat('a', $length), 'rows' => array_fill(0, $entries, ['x' => '1'])], \JSON_THROW_ON_ERROR);

        // WHEN
        $long = self::apply($plan, $object(1_000_000, 2));
        $often = self::apply($plan, $object(100_000, 1000));
        $fits = self::apply($plan, $object(100, 1000));

        // THEN
        $message = \sprintf('Computing the values of this object goes through more than %d bytes.', ComputingCost::MAX_BYTES);
        self::assertSame(['/rows/1/y migration.not_computed' => $message, '/rows/0/y object.value_not_valid' => 'The text has more than 1000000 characters.'], self::findings($long->findings));
        self::assertGreaterThan(900, \count($often->findings));
        self::assertSame([], self::findings($fits->findings));
    }

    /** @return string|int|float|bool|null the value, or why there is none */
    private static function compute(string $kind, string $formula, string $object): string|int|float|bool|null
    {
        $made = self::apply(self::planWith($kind, $formula), $object);

        if ($made->content === null) {
            return $made->findings->errors[0]->message;
        }

        /** @var array{made?: string|int|float|bool} $document */
        $document = json_decode($made->content->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $value = $document['made'] ?? null;

        // JSON writes 7.0 as 7.
        return $kind === 'decimal' && $value !== null ? (float) $value : $value;
    }

    private static function refusalOf(string $kind, string $formula): string
    {
        return implode("\n", self::refusal(self::fieldsBefore(), self::fieldsAfter($kind), self::steps($formula)));
    }

    private static function planWith(string $kind, string $formula): MigrationPlan
    {
        return self::plan(self::fieldsBefore(), self::fieldsAfter($kind), self::steps($formula));
    }

    /** @return list<array<string, array<string, string>>> */
    private static function steps(string $formula): array
    {
        return [['set' => ['field' => 'made', 'value' => $formula]]];
    }

    /** @return array<string, Described> */
    private static function fieldsBefore(): array
    {
        $number = ['kind' => 'decimal', 'precision' => 15, 'scale' => 2];

        return [
            'a' => self::TEXT, 'b' => self::TEXT, 'none' => self::TEXT, 'n' => ['kind' => 'integer'], 'm' => ['kind' => 'integer'], 'none_n' => ['kind' => 'integer'], 'd' => $number,
            'yes' => ['kind' => 'boolean'], 'no' => ['kind' => 'boolean'], 'unknown' => ['kind' => 'boolean'], 'on' => ['kind' => 'date'], 'at' => ['kind' => 'datetime'], 'c' => ['kind' => 'choice', 'options' => ['x']], 'f' => ['kind' => 'file'],
            'p' => ['kind' => 'structure', 'fields' => ['x' => self::TEXT]], 'rows' => ['kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => ['x' => self::TEXT]]],
        ];
    }

    /** @return array<string, Described> */
    private static function fieldsAfter(string $kind): array
    {
        return ['made' => ['kind' => $kind] + ($kind === 'decimal' ? ['precision' => 15, 'scale' => 2] : [])] + self::fieldsBefore();
    }
}
