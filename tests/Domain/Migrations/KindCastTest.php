<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\KindCast;
use App\Domain\Types\Field\Field;
use PHPUnit\Framework\Attributes\DataProvider;

/** @phpstan-import-type Described from MigrationTestCase */
final class KindCastTest extends MigrationTestCase
{
    private const array DECIMAL = ['kind' => 'decimal', 'precision' => 15, 'scale' => 2];

    /** @param Described $to */
    #[DataProvider('values')]
    public function testAValueBecomesOneOfAnotherKindOrIsRefused(string $from, array $to, string $value, ?string $expected): void
    {
        // GIVEN
        $former = ['a' => ($from === 'decimal' ? self::DECIMAL : ['kind' => $from]) + ($from === 'choice' ? ['options' => ['x', 'y']] : [])];
        $strict = self::plan($former, ['a' => $to], [['cast' => ['field' => 'a']]]);
        $lenient = self::plan($former, ['a' => $to], [['cast' => ['field' => 'a', 'on_error' => 'null']]]);
        $json = \sprintf('{"a":%s}', $value);

        // WHEN
        $made = self::apply($strict, $json);
        $loose = self::apply($lenient, $json);

        // THEN
        self::assertSame($expected === null ? null : \sprintf('{"a":%s}', $expected), $made->content?->toJson());
        self::assertSame($expected === null, isset($made->findings->errors[0]) && $made->findings->errors[0]->pointer->segments[0] === 'a');
        self::assertSame($expected === null ? '{}' : \sprintf('{"a":%s}', $expected), $loose->content?->toJson());
        self::assertSame($expected === null ? ['a'] : [], array_column($loose->emptied, 'value'));
    }

    /** @return iterable<array{string, Described, string, ?string}> */
    public static function values(): iterable
    {
        $integer = ['kind' => 'integer'];
        $date = ['kind' => 'date'];
        $moment = ['kind' => 'datetime'];
        $boolean = ['kind' => 'boolean'];
        $choice = ['kind' => 'choice', 'options' => ['x']];

        foreach (['0' => 0, '12' => 12, '-12' => -12, '12.00' => 12, '-0' => 0, '9223372036854775807' => \PHP_INT_MAX, '-9223372036854775808' => \PHP_INT_MIN] as $text => $number) {
            yield ['text', $integer, \sprintf('"%s"', $text), (string) $number];
        }

        foreach (['', ' 12', '12 ', '+12', '007', '-', '--1', '-07', '--0', '1e3', '12.', '.0', '12.50', '12,00', '9223372036854775808', '-9223372036854775809', 'a', '0x1A', '12\n'] as $text) {
            yield ['text', $integer, \sprintf('"%s"', $text), null];
        }

        foreach (['12' => '12', '12.5' => '12.5', '-0.25' => '-0.25', '0.10' => '0.1', '12.500000000000000000' => '12.5', '1234567890123.45' => '1234567890123.45', '-0.00' => '0'] as $text => $number) {
            yield ['text', self::DECIMAL, \sprintf('"%s"', $text), $number];
        }

        // Read as a number, the first of them would be 0.1.
        foreach (['0.1000000000000000055511151231257827', '12.345', '12345678901234.5', '01.5', '1.', '.5', '1e2', '1 000', '1,5', 'NaN', '12.5\n'] as $text) {
            yield ['text', self::DECIMAL, \sprintf('"%s"', $text), null];
        }

        yield ['text', $date, '"2026-02-28"', '"2026-02-28"'];
        yield ['text', $date, '"2026-02-29"', null];
        yield ['text', $date, '"28.02.2026"', null];
        yield ['text', $date, '"2026-02-28T10:00:00Z"', null];
        yield ['text', $moment, '"2026-01-01T00:30:00+01:00"', '"2025-12-31T23:30:00Z"'];
        yield ['text', $moment, '"2026-01-01T00:30:00"', null];
        yield ['text', $moment, '"2026-01-01"', null];
        yield ['text', $boolean, '"true"', 'true'];
        yield ['text', $boolean, '"false"', 'false'];
        yield ['text', $boolean, '"TRUE"', null];
        yield ['text', $boolean, '"1"', null];
        yield ['text', $choice, '"x"', '"x"'];
        yield ['text', $choice, '"X"', null];
        yield ['integer', self::TEXT, '-7', '"-7"'];
        yield ['integer', self::TEXT + ['max_length' => 1], '10', null];
        yield ['integer', self::DECIMAL, '7', '7'];
        yield ['integer', self::DECIMAL, '10000000000000', null];
        yield ['integer', self::DECIMAL, '9007199254740993', null];
        yield ['decimal', self::TEXT, '12.5', '"12.50"'];
        yield ['decimal', $integer, '12', '12'];
        yield ['decimal', $integer, '12.5', null];
        yield ['date', self::TEXT, '"2026-02-28"', '"2026-02-28"'];
        yield ['date', $moment, '"2026-02-28"', '"2026-02-28T00:00:00Z"'];
        yield ['datetime', self::TEXT, '"2026-01-01T00:30:00+01:00"', '"2025-12-31T23:30:00Z"'];
        yield ['datetime', $date, '"2026-01-01T00:30:00+01:00"', '"2025-12-31"'];
        yield ['boolean', self::TEXT, 'true', '"true"'];
        yield ['boolean', self::TEXT, 'false', '"false"'];
        yield ['choice', self::TEXT, '"x"', '"x"'];
        yield ['text', ['kind' => 'list', 'of' => self::TEXT], '"x"', '["x"]'];
        yield ['text', ['kind' => 'list', 'of' => self::TEXT + ['max_length' => 1]], '"xy"', null];
    }

    public function testOnlyTheseKindsBecomeEachOther(): void
    {
        // GIVEN
        $possible = [
            'text' => ['integer', 'decimal', 'date', 'datetime', 'boolean', 'choice'],
            'integer' => ['text', 'decimal'],
            'decimal' => ['text', 'integer'],
            'date' => ['text', 'datetime'],
            'datetime' => ['text', 'date'],
            'boolean' => ['text'],
            'choice' => ['text'],
        ];

        foreach (self::kinds() as $from => $former) {
            foreach (self::kinds() as $to => $new) {
                // WHEN
                $isPossible = KindCast::isPossible($former, $new);
                $inLists = KindCast::isPossible(self::listOf($from), self::listOf($to));

                // THEN
                $expected = \in_array($to, $possible[$from] ?? [], true);
                self::assertSame([$expected, $expected], [$isPossible, $inLists], $from . ' to ' . $to);
                self::assertSame($from === $to, KindCast::isPossible($former, self::listOf($to)), $from . ' to a list of ' . $to);
                self::assertFalse(KindCast::isPossible(self::listOf($from), $new));
            }
        }
    }

    public function testAListOfReferencesPointsWhereTheReferenceDid(): void
    {
        self::assertFalse(KindCast::isPossible(self::kinds()['reference'], self::listOf('reference', ['to' => 'team'])));
    }

    public function testAStructureBecomesNothingElse(): void
    {
        // GIVEN
        $structure = ['kind' => 'structure', 'fields' => ['x' => self::TEXT]];

        // THEN
        self::assertFalse(KindCast::isPossible(self::field($structure), self::field(['kind' => 'list', 'of' => $structure])));
        self::assertFalse(KindCast::isPossible(self::field($structure), self::field(self::TEXT)));
    }

    /** @return array<string, Field> */
    private static function kinds(): array
    {
        return array_map(self::field(...), self::described());
    }

    /** @param array<string, mixed> $members */
    private static function listOf(string $kind, array $members = []): Field
    {
        return self::field(['kind' => 'list', 'of' => $members + self::described()[$kind]]);
    }

    /** @return array<string, Described> */
    private static function described(): array
    {
        $kinds = ['text' => [], 'integer' => [], 'decimal' => self::DECIMAL, 'date' => [], 'datetime' => [], 'boolean' => [], 'choice' => ['options' => ['x']], 'external_address' => [], 'reference' => ['to' => 'unit'], 'file' => []];

        foreach ($kinds as $kind => $members) {
            $kinds[$kind] = ['kind' => $kind] + $members;
        }

        return $kinds;
    }

    /** @param Described $field */
    private static function field(array $field): Field
    {
        foreach (self::definition(['a' => $field])->fields as $one) {
            return $one;
        }

        self::fail('There is no field.');
    }
}
