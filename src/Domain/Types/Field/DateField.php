<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\DateValue;
use Ingot\Tree\JsonNode;

final class DateField extends Field
{
    public function read(JsonNode $json): DateValue
    {
        return new DateValue($json->string());
    }
}
