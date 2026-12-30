<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;

/** The first of the objects that depend on another. */
final readonly class ShownDependents
{
    /** @var array<ShownObject|ObjectId> an id for an object on the way here */
    public array $objects;

    /** @param string|null $next the cursor of the list that goes on, null when there are no more */
    public function __construct(public ?string $next, ShownObject|ObjectId ...$objects)
    {
        $this->objects = $objects;
    }
}
