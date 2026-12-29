<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class DateValue extends FieldValue
{
    public function __construct(string $date)
    {
        [$year, $month, $day] = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? explode('-', $date) : ['0', '0', '0'];

        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            throw new ValueNotValid('A date is a day of the calendar, written like 2026-12-31.');
        }

        parent::__construct($date);
    }
}
