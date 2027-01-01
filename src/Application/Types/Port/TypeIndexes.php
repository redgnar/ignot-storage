<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\Exception\DefinitionLockTaken;
use App\Application\Types\Exception\ValuesShared;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** The indexes of a type that has objects already: those of its filterable fields, of its lookups and of its unique fields. */
interface TypeIndexes
{
    /**
     * Changes nothing. A field the tables do not have yet has no value in any object.
     *
     * @throws ValuesShared
     */
    public function refuseSharedValues(TypeDefinition $definition, MajorVersion $major): void;

    /**
     * Builds those that are missing, or were left half built. Objects are read meanwhile, and written where the database allows it.
     *
     * @throws ValuesShared when a value came to be shared meanwhile
     * @throws DefinitionLockTaken
     */
    public function build(TypeDefinition $definition, MajorVersion $major): void;

    /** Drops those the definition does not need. */
    public function dropOthers(TypeDefinition $definition, MajorVersion $major): void;
}
