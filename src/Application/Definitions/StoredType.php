<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;

final readonly class StoredType
{
    /** @param bool $isMigrating whether there is one that is not over */
    public function __construct(
        public TypeName $name,
        public TypeVersion $version,
        public DefinitionJson $definition,
        public StoredMigrations $migrations = new StoredMigrations(),
        public bool $isMigrating = false,
    ) {}

    public function bytes(): int
    {
        return array_reduce(
            iterator_to_array($this->migrations),
            static fn(int $bytes, StoredMigration $one): int => $bytes + \strlen($one->from->text) + \strlen($one->request->text),
            \strlen($this->definition->text),
        );
    }
}
