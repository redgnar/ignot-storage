<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\DecimalPrecision;

/** Reads a number the way JSON writes one, without an exponent, and only when no digit is lost. */
final class WrittenNumber
{
    public static function whole(string $written): ?int
    {
        // What only looks like one, such as "007", is a code of something.
        if (preg_match('/^(?:-(?=0))?(-?(?:0|[1-9]\d*))(?:\.0+)?$/D', $written, $parts) !== 1) {
            return null;
        }

        $digits = $parts[1];

        return (string) (int) $digits === $digits ? (int) $digits : null;
    }

    public static function decimal(string $written): ?float
    {
        if (preg_match('/^-?(0|[1-9]\d*)(?:\.(\d+))?$/D', $written, $parts) !== 1) {
            return null;
        }

        $digits = ltrim($parts[1] . rtrim($parts[2] ?? '', '0'), '0');

        if (\strlen($digits) > DecimalPrecision::MAX) {
            return null;
        }

        // A zero has no sign.
        return $digits === '' ? 0.0 : (float) $written;
    }
}
