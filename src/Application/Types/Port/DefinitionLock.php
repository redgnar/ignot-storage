<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Application\Types\Exception\DefinitionLockTaken;

interface DefinitionLock
{
    /**
     * Runs the work while nobody else defines a type. What the work wrote before it failed is
     * undone where the database can undo the creation of a table, and stays where it cannot.
     *
     * @param callable(): void $work
     *
     * @param-immediately-invoked-callable $work
     *
     * @throws DefinitionLockTaken
     */
    public function hold(callable $work): void;

    /**
     * As hold(), for work that takes long. Where the database allows it, others write objects meanwhile, and what the
     * work wrote before it failed stays.
     *
     * @param callable(): void $work
     *
     * @param-immediately-invoked-callable $work
     *
     * @throws DefinitionLockTaken
     */
    public function holdForLong(callable $work): void;
}
