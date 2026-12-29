<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\IntegerValue;
use Ingot\Tree\JsonNode;

final class IntegerField extends Field
{
    public function read(JsonNode $json): IntegerValue
    {
        return new IntegerValue($json->int());
    }
}
