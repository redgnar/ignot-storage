<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;

interface TypeTables
{
    /** Every table of a new type. Interrupted, it may leave some behind: drop() before trying again. */
    public function create(TypeDefinition $definition, MajorVersion $major): void;

    /** Drops the tables with everything in them. A table that is not there is not an error. */
    public function drop(TypeName $type, MajorVersion $major): void;
}
