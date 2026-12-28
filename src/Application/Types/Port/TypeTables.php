<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Domain\Types\TypeDefinition;

interface TypeTables
{
    /** Interrupted, it may leave a part of the table behind: drop() before trying again. */
    public function create(TypeDefinition $definition, int $major): void;

    /** Drops the table with everything in it. A table that is not there is not an error. */
    public function drop(string $type, int $major): void;
}
