<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Value\DateTimeValue;

final class DateTimeFieldDocument extends FieldWithRangeDocument
{
    public private(set) ?string $min = null;

    public private(set) ?string $max = null;

    public function lowest(): ?DateTimeValue
    {
        return $this->min === null ? null : new DateTimeValue($this->min);
    }

    public function highest(): ?DateTimeValue
    {
        return $this->max === null ? null : new DateTimeValue($this->max);
    }
}
