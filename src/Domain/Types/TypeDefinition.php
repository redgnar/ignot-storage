<?php

declare(strict_types=1);

namespace App\Domain\Types;

final readonly class TypeDefinition
{
    public const int MAX_FIELDS = 100;

    /** MariaDB allows 64 indexes on a table. */
    public const int MAX_FILTERABLE_FIELDS = 32;

    /**
     * MariaDB logs an update on one page of 16 KB: the part of the old row kept in place, up to
     * 8 KB, and every indexed value in full. A character takes up to four bytes.
     */
    public const int MAX_FILTERABLE_CHARACTERS = 1500;

    /** @param non-empty-list<Field\Field> $fields */
    public function __construct(
        public string $name,
        public string $description,
        public array $fields,
    ) {}

    public function equals(self $other): bool
    {
        // The == operator would find the options "1" and "01" equal.
        return serialize($this) === serialize($other);
    }
}
