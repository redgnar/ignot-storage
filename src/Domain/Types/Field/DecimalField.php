<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DecimalValue;
use Ingot\Tree\JsonNode;

final class DecimalField extends Field
{
    public private(set) DecimalPrecision $precision;

    public private(set) DecimalScale $scale;

    public function read(JsonNode $json): DecimalValue
    {
        return new DecimalValue($json->float(), $this->precision, $this->scale);
    }
}
