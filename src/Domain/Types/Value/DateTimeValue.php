<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Transparent;

/** A moment to the second, written in UTC. */
#[Transparent]
final readonly class DateTimeValue extends OrderedValue
{
    private const string PATTERN = '/^(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D';

    public function __construct(string $value)
    {
        if (preg_match(self::PATTERN, $value, $parts) !== 1) {
            throw new ValueNotValid('A moment has a date, a time and an offset, written like 2026-12-31T23:59:59+01:00.');
        }

        new DateValue($parts[1]);

        if (trim($parts[3], '.0') !== '') {
            throw new ValueNotValid('A moment is kept to the second, and this one has a fraction of it.');
        }

        // PHP reads a "Z" twenty times slower than an offset, which a page of moments would feel.
        $utc = new \DateTimeImmutable(str_replace('Z', '+00:00', $value))->setTimezone(new \DateTimeZone('UTC'));

        if (\in_array($utc->format('Y'), ['0000', '10000'], true)) {
            throw new ValueNotValid('In UTC, the moment is outside the years 1 to 9999.');
        }

        $written = $utc->format('Y-m-d\TH:i:s\Z');
        parent::__construct($written, $written);
    }
}
