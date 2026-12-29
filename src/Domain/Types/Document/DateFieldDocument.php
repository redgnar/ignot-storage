<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Value\DateValue;

final class DateFieldDocument extends FieldWithRangeDocument
{
    public private(set) ?string $min = null;

    public private(set) ?string $max = null;

    public function lowest(): ?DateValue
    {
        return $this->min === null ? null : new DateValue($this->min);
    }

    public function highest(): ?DateValue
    {
        return $this->max === null ? null : new DateValue($this->max);
    }
}
