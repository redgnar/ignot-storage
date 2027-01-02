<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

/** A definition as it was sent: its shape is right, and its rules are not checked yet. */
final readonly class DefinitionDocument
{
    /**
     * @param list<FieldDocument> $fields
     * @param list<LookupDocument> $lookups
     * @param list<list<string>> $unique
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $fields,
        public ?bool $versioned = null,
        public ?bool $audited = null,
        public ?bool $erasable = null,
        public array $lookups = [],
        public array $unique = [],
    ) {}
}
