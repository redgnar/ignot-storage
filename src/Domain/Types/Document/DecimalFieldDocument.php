<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Field\DecimalLimit;
use App\Domain\Types\Field\DecimalPrecision;
use App\Domain\Types\Field\DecimalScale;
use App\Domain\Types\Value\DecimalValue;

final class DecimalFieldDocument extends FieldWithRangeDocument
{
    public private(set) int $precision;

    public private(set) int $scale;

    public private(set) ?float $min = null;

    public private(set) ?float $max = null;

    public function lowest(): ?DecimalValue
    {
        return $this->limit($this->min);
    }

    public function highest(): ?DecimalValue
    {
        return $this->limit($this->max);
    }

    private function limit(?float $limit): ?DecimalValue
    {
        return $limit === null ? null : new DecimalLimit($limit)->in(new DecimalPrecision($this->precision), new DecimalScale($this->scale));
    }
}
