<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Value\IntegerValue;

final class IntegerFieldDocument extends FieldWithRangeDocument
{
    public private(set) ?int $min = null;

    public private(set) ?int $max = null;

    public function lowest(): ?IntegerValue
    {
        return $this->min === null ? null : new IntegerValue($this->min);
    }

    public function highest(): ?IntegerValue
    {
        return $this->max === null ? null : new IntegerValue($this->max);
    }
}
