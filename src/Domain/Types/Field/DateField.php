<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DateValue;
use App\Domain\Types\Value\ValueRange;
use Ingot\Tree\JsonNode;

final class DateField extends SimpleField
{
    public private(set) ?DateValue $min = null;

    public private(set) ?DateValue $max = null;

    public function read(JsonNode $json): DateValue
    {
        return new ValueRange($this->min, $this->max)->hold(new DateValue($json->string()));
    }
}
