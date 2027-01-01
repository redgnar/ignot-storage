<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Value\TextValue;
use Ingot\Attribute\Name as Key;
use Ingot\Tree\JsonNode;

final class TextField extends SimpleField
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        bool $required = false,
        bool $filterable = false,
        #[Key('max_length')]
        public readonly TextMaxLength $maxLength = new TextMaxLength(),
        #[Key('min_length')]
        public readonly TextMinLength $minLength = new TextMinLength(),
        public readonly bool $searchable = false,
    ) {
        if ($searchable && $maxLength->value > TextMaxLength::MAX_SEARCHABLE) {
            throw new ValueNotValid(\sprintf('A searchable text has at most %d characters.', TextMaxLength::MAX_SEARCHABLE));
        }

        parent::__construct($name, $classification, $description, $required, $filterable);
    }

    public function characters(): int
    {
        return $this->maxLength->value;
    }

    public function read(JsonNode $json): TextValue
    {
        return new TextValue($json->string(), $this->minLength, $this->maxLength);
    }
}
