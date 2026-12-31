<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** The indexes behind the lookups of a type that has objects already. */
interface LookupIndexes
{
    /** Builds those that are missing, or were left half built. Objects are read meanwhile, and written where the database allows it. */
    public function build(TypeDefinition $definition, MajorVersion $major): void;

    /** Drops those no lookup of the definition needs. */
    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void;
}
