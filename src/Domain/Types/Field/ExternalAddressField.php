<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\ExternalAddressValue;
use Ingot\Tree\JsonNode;

final class ExternalAddressField extends Field
{
    public function read(JsonNode $json): ExternalAddressValue
    {
        return new ExternalAddressValue($json->string());
    }
}
