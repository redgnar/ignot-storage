<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Field\Fields;

final readonly class TypeDefinition
{
    /**
     * @param bool $versioned whether revisions of its objects are kept
     * @param bool $audited whether it is kept who changed which fields of its objects
     * @param bool $erasable whether an object can be deleted with the content of its revisions
     * @param Lookups $lookups the lists that stay fast however many objects there are
     */
    public function __construct(
        public TypeName $name,
        public Description $description,
        public Fields $fields,
        public bool $versioned = false,
        public bool $audited = false,
        public bool $erasable = false,
        public Lookups $lookups = new Lookups(),
    ) {
        $lookups->checkAgainst($fields);
    }

    public function withLookups(Lookups $lookups): self
    {
        return new self($this->name, $this->description, $this->fields, $this->versioned, $this->audited, $this->erasable, $lookups);
    }

    public function equals(self $other): bool
    {
        // The == operator would find the options "1" and "01" equal, and serialize() tells a
        // value used twice from two equal ones.
        return var_export($this, true) === var_export($other, true);
    }
}
