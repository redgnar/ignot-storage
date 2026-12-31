<?php

declare(strict_types=1);

namespace App\Application\Migrations\Formula;

use App\Domain\Migrations\ComputingCost;
use App\Domain\Migrations\WrittenNumber;
use App\Domain\Types\Exception\ValueNotValid;

/** Everything a formula can do with values. */
final class FormulaWork
{
    /** So that many small parts are limited like a few long texts. */
    private const int PART = 100;

    /** From here on a decimal number is not exact to the unit. */
    private const float TOO_LARGE = 1e15;

    /** Beyond any text, and as a decimal number still exact. */
    private const int FAR = 1_000_000_000;

    public function __construct(private readonly ComputingCost $cost) {}

    /** @throws ValueNotValid */
    public function part(): void
    {
        $this->cost->take(self::PART);
    }

    /** @throws ValueNotValid */
    public function read(string $text): string
    {
        return $this->made($text);
    }

    /** @throws ValueNotValid */
    public function join(string $one, string $other): string
    {
        return $this->made($one . $other);
    }

    /** @throws ValueNotValid */
    public function lower(string $text): string
    {
        return $this->made(mb_strtolower($text, 'UTF-8'));
    }

    /** @throws ValueNotValid */
    public function upper(string $text): string
    {
        return $this->made(mb_strtoupper($text, 'UTF-8'));
    }

    /** @throws ValueNotValid */
    public function trim(string $text): string
    {
        return $this->made(mb_trim($text, encoding: 'UTF-8'));
    }

    /** @throws ValueNotValid */
    public function length(string $text): int
    {
        $this->cost->take(\strlen($text));

        return mb_strlen($text, 'UTF-8');
    }

    /** @throws ValueNotValid */
    public function substring(string $text, int|float $start, int|float $length): string
    {
        $this->cost->take(\strlen($text));

        return $this->made(mb_substr($text, self::whole($start, self::FAR), self::whole($length, self::FAR), 'UTF-8'));
    }

    /** @throws ValueNotValid */
    public function replace(string $text, string $search, string $by): string
    {
        if ($search === '') {
            throw new ValueNotValid('An empty text cannot be replaced.');
        }

        $this->cost->take(\strlen($text));
        $this->cost->take(substr_count($text, $search) * \strlen($by));

        return $this->made(str_replace($search, $by, $text));
    }

    /** @throws ValueNotValid */
    public function number(string $text): int|float
    {
        return WrittenNumber::whole($text) ?? WrittenNumber::decimal($text) ?? throw new ValueNotValid('A text is not a number, written like 12 or 12.5, of up to 15 digits.');
    }

    /** @throws ValueNotValid */
    public function round(int|float $number, int|float $digits): int|float
    {
        $places = self::whole($digits, 15);

        return $places === 0 ? (int) self::exact(round($number)) : self::exact(round($number, $places));
    }

    /** @throws ValueNotValid */
    public function calculate(string $operator, int|float $one, int|float $other): int|float
    {
        if ($operator === '/' && (float) $other === 0.0) {
            throw new ValueNotValid('A number is divided by zero.');
        }

        return self::exact(match ($operator) {
            '+' => $one + $other,
            '-' => $one - $other,
            '*' => $one * $other,
            default => $one / $other,
        });
    }

    /** As the cast to a text writes it. */
    public static function written(string|int|float|bool $value): string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (!\is_float($value) || $value === 0.0) {
            return (string) $value;
        }

        // PHP writes small numbers with an exponent.
        $decimals = max(0, 14 - (int) floor(log10(abs($value))));

        return $decimals === 0 ? \sprintf('%.0F', $value) : rtrim(rtrim(\sprintf('%.' . min($decimals, 50) . 'F', $value), '0'), '.');
    }

    /** Fifteen digits are kept, so that 0.1 + 0.2 is 0.3. */
    private static function exact(int|float $number): int|float
    {
        if (\is_float($number) && !(abs($number) < self::TOO_LARGE)) {
            throw new ValueNotValid('A computed number is too large.');
        }

        return \is_int($number) ? $number : (float) \sprintf('%.14e', $number);
    }

    private static function whole(int|float $number, int $max): int
    {
        if (floor($number) !== (float) $number || $number > $max || $number < -$max) {
            throw new ValueNotValid('A position, a length or a number of digits is not a whole number that can be used.');
        }

        return (int) $number;
    }

    private function made(string $text): string
    {
        $this->cost->take(\strlen($text));

        return $text;
    }
}
