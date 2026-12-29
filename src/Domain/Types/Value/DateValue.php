<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Transparent;

#[Transparent]
final readonly class DateValue extends OrderedValue
{
    public function __construct(string $value)
    {
        [$year, $month, $day] = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? explode('-', $value) : ['0', '0', '0'];

        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            throw new ValueNotValid('A date is a day of the calendar, written like 2026-12-31.');
        }

        parent::__construct($value, $value);
    }
}
