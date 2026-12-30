<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\BooleanValue;
use Ingot\Tree\JsonNode;

final class BooleanField extends SimpleField
{
    public function read(JsonNode $json): BooleanValue
    {
        return new BooleanValue($json->bool());
    }
}
