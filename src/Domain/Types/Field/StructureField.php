<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;

/** Fields that belong together, such as those of an address. */
final class StructureField extends Field
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        public readonly Fields $fields,
        bool $required = false,
    ) {
        if (array_any(iterator_to_array($fields), static fn(Field $field): bool => !$field instanceof SimpleField)) {
            throw new ValueNotValid('A structure holds simple fields only.');
        }

        $fields->checkInside($required);
        parent::__construct($name, $classification, $description, $required);
    }

    /** What somebody sees of it. They can miss a value that is required when nothing they see is. */
    public function showing(Fields $fields): self
    {
        return clone($this, ['fields' => $fields, 'required' => $this->required && $fields->fillAsMuchAs($this->fields)]);
    }
}
