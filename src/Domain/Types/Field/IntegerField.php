<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\IntegerValue;
use App\Domain\Types\Value\ValueRange;
use Ingot\Tree\JsonNode;

final class IntegerField extends SimpleField
{
    public private(set) ?IntegerValue $min = null;

    public private(set) ?IntegerValue $max = null;

    public function read(JsonNode $json): IntegerValue
    {
        return new ValueRange($this->min, $this->max)->hold(new IntegerValue($json->int()));
    }
}
