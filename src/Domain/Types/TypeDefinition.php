<?php

declare(strict_types=1);

namespace App\Domain\Types;

final readonly class TypeDefinition
{
    public const int MAX_FIELDS = 100;

    /** MariaDB allows 64 indexes on a table. */
    public const int MAX_FILTERABLE_FIELDS = 32;

    /** @param non-empty-list<Field\Field> $fields */
    public function __construct(
        public string $name,
        public string $description,
        public array $fields,
    ) {}
}
