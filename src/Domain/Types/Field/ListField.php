<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Name as Key;

/** Entries of one kind, in the order they were written in. */
final class ListField extends Field
{
    public function __construct(
        FieldName $name,
        Classification $classification,
        Description $description,
        public readonly Field $of,
        bool $required = false,
        #[Key('max_items')]
        public readonly MaxItems $maxItems = new MaxItems(),
    ) {
        if ($of instanceof self) {
            throw new ValueNotValid('A list holds no other list.');
        }

        parent::__construct($name, $classification, $description, $required);
        $this->fields()->checkInside($required);
    }

    /** As StructureField::showing(), for each of its entries. */
    public function showing(Fields $fields): self
    {
        return $this->of instanceof StructureField
            ? clone($this, ['of' => $this->of->showing($fields), 'required' => $this->required && $fields->fillAsMuchAs($this->of->fields)])
            : $this;
    }

    /** What an entry is made of: the fields of a structure, or the entry itself. */
    public function fields(): Fields
    {
        return $this->of instanceof StructureField ? $this->of->fields : new Fields($this->of);
    }
}
