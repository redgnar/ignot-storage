<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** The indexes of a type that has objects already: those of its filterable fields and of its lookups. */
interface TypeIndexes
{
    /** Builds those that are missing, or were left half built. Objects are read meanwhile, and written where the database allows it. */
    public function build(TypeDefinition $definition, MajorVersion $major): void;

    /** Drops those the definition does not need. */
    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void;
}
