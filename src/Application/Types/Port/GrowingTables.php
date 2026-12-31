<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\TypeGrowth;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;

/** The tables of a type that changes while its objects are read and written. */
interface GrowingTables
{
    /**
     * Makes the tables fit both definitions, except for indexes. What an interrupted change left is removed first.
     *
     * Whoever writes by the former definition can go on, so afterwards a new structure may miss rows of the newest objects.
     */
    public function prepare(TypeGrowth $growth): void;

    /**
     * Adds the rows that are missing, and saves the type, while nobody writes its objects.
     *
     * @param callable(): void $save may be run again
     *
     * @param-immediately-invoked-callable $save
     */
    public function switch(TypeGrowth $growth, callable $save): void;

    /** Adds what could not be there while objects were written by the former definition. */
    public function finish(TypeDefinition $definition, MajorVersion $major): void;
}
