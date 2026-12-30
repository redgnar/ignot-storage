<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Value\ChoiceValue;
use Ingot\Tree\JsonNode;

final class ChoiceField extends SimpleField
{
    public private(set) ChoiceOptions $options;

    public function characters(): int
    {
        return ChoiceOption::MAX_LENGTH;
    }

    public function read(JsonNode $json): ChoiceValue
    {
        return new ChoiceValue(new ChoiceOption($json->string()), $this->options);
    }
}
