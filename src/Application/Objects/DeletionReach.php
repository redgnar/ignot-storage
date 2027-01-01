<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKeys;

/** How far a deletion goes at the moment. */
final readonly class DeletionReach
{
    /**
     * @param ObjectKeys $gone also those it begins with
     * @param ObjectKeys $cleared those that stay and lose a reference
     */
    public function __construct(public ObjectKeys $gone = new ObjectKeys(), public ObjectKeys $cleared = new ObjectKeys()) {}

    public function with(self $other): self
    {
        return new self($this->gone->with($other->gone), $this->cleared->with($other->cleared));
    }

    /** What is not in the other one, or is only cleared there and goes here. */
    public function beyond(self $other): self
    {
        return new self($this->gone->without($other->gone), $this->cleared->without($other->gone)->without($other->cleared));
    }

    public function isEmpty(): bool
    {
        return \count($this->gone) + \count($this->cleared) === 0;
    }
}
