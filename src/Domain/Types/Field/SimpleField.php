<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Value\SimpleValue;
use Ingot\Error\MappingFailed;
use Ingot\Tree\JsonNode;

/** A field with one value, which has a column of its own. */
abstract class SimpleField extends Field
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        bool $required = false,
        public readonly bool $filterable = false,
    ) {
        parent::__construct($name, $classification, $description, $required);
    }

    /**
     * @throws MappingFailed when it is not the JSON type of this kind
     * @throws ValueNotValid when the field does not allow the value
     */
    abstract public function read(JsonNode $json): SimpleValue;

    /** The longest value, for a kind whose values are text of a limited length. */
    public function characters(): int
    {
        return 0;
    }
}
