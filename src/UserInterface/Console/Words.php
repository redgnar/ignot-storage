<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

/** Numbers as a person says them. */
final class Words
{
    public static function seconds(float $seconds): string
    {
        return match (true) {
            $seconds < 0.001 => 'less than 1 ms',
            $seconds < 0.0995 => \sprintf('%.0f ms', $seconds * 1000),
            $seconds < 10 => \sprintf('%.2f s', $seconds),
            $seconds < 120 => \sprintf('%.0f s', $seconds),
            $seconds < 2 * 3600 => \sprintf('%.0f minutes', $seconds / 60),
            $seconds < 2 * 86400 => \sprintf('%.0f hours', $seconds / 3600),
            default => \sprintf('%.0f days', $seconds / 86400),
        };
    }

    public static function times(int $number): string
    {
        return match ($number) {
            1 => 'once',
            2 => 'twice',
            default => self::number($number) . ' times',
        };
    }

    public static function number(int $number): string
    {
        return number_format($number, thousands_separator: ' ');
    }

    public static function since(\DateTimeImmutable $then, \DateTimeImmutable $now): string
    {
        return self::seconds(max(0, $now->getTimestamp() - $then->getTimestamp()));
    }

    /** @param list<string> $things */
    public static function and(array $things): string
    {
        $last = array_pop($things);

        return $things === [] ? (string) $last : implode(', ', $things) . ' and ' . $last;
    }
}
