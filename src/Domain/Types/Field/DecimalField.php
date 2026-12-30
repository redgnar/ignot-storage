<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DecimalValue;
use App\Domain\Types\Value\ValueRange;
use Ingot\Tree\JsonNode;

final class DecimalField extends SimpleField
{
    public private(set) DecimalPrecision $precision;

    public private(set) DecimalScale $scale;

    public private(set) ?DecimalLimit $min = null;

    public private(set) ?DecimalLimit $max = null;

    public function read(JsonNode $json): DecimalValue
    {
        return new ValueRange(
            $this->min?->in($this->precision, $this->scale),
            $this->max?->in($this->precision, $this->scale),
        )->hold(new DecimalValue($json->float(), $this->precision, $this->scale));
    }
}
