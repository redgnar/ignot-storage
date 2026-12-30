<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DateTimeValue;
use App\Domain\Types\Value\ValueRange;
use Ingot\Tree\JsonNode;

final class DateTimeField extends SimpleField
{
    public private(set) ?DateTimeValue $min = null;

    public private(set) ?DateTimeValue $max = null;

    public function read(JsonNode $json): DateTimeValue
    {
        return new ValueRange($this->min, $this->max)->hold(new DateTimeValue($json->string()));
    }
}
