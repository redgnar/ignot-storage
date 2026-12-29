<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DateTimeValue;
use Ingot\Tree\JsonNode;

final class DateTimeField extends Field
{
    public function read(JsonNode $json): DateTimeValue
    {
        return new DateTimeValue($json->string());
    }
}
