<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\SimpleField;

final readonly class TypeDefinition
{
    /**
     * @param bool $versioned whether revisions of its objects are kept
     * @param bool $audited whether it is kept who changed which fields of its objects
     * @param bool $erasable whether an object can be deleted with the content of its revisions
     * @param Lookups $lookups the lists that stay fast however many objects there are
     * @param UniqueRules $unique the fields no two objects have the same values in
     */
    public function __construct(
        public TypeName $name,
        public Description $description,
        public Fields $fields,
        public bool $versioned = false,
        public bool $audited = false,
        public bool $erasable = false,
        public Lookups $lookups = new Lookups(),
        public UniqueRules $unique = new UniqueRules(),
    ) {
        $lookups->checkAgainst($fields);
        $unique->checkAgainst($fields);
    }

    public function withLookups(Lookups $lookups): self
    {
        return new self($this->name, $this->description, $this->fields, $this->versioned, $this->audited, $this->erasable, $lookups, $this->unique);
    }

    /** What somebody sees of it. What needs a field they cannot compare would name it. */
    public function showing(Fields $fields): self
    {
        $comparable = array_filter(iterator_to_array($fields), static fn(Field $field): bool => $field instanceof SimpleField);
        $names = new FieldNames(...array_map(static fn(Field $field): FieldName => $field->name, $comparable));
        $lookups = array_filter(iterator_to_array($this->lookups), static fn(Lookup $lookup): bool => array_all(iterator_to_array($lookup->fields()), $names->has(...)));
        $unique = array_filter(iterator_to_array($this->unique), static fn(UniqueFields $rule): bool => array_all(iterator_to_array($rule), $names->has(...)));

        return new self($this->name, $this->description, $fields, $this->versioned, $this->audited, $this->erasable, new Lookups(...$lookups), new UniqueRules(...$unique));
    }

    public function equals(self $other): bool
    {
        // The == operator would find the options "1" and "01" equal, and serialize() tells a
        // value used twice from two equal ones.
        return var_export($this, true) === var_export($other, true);
    }
}
