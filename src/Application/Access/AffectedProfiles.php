<?php

declare(strict_types=1);

namespace App\Application\Access;

/** @implements \IteratorAggregate<int, AffectedProfile> */
final readonly class AffectedProfiles implements \Countable, \IteratorAggregate
{
    /** @var list<AffectedProfile> */
    private array $profiles;

    public function __construct(AffectedProfile ...$profiles)
    {
        $this->profiles = array_values($profiles);
    }

    public function count(): int
    {
        return \count($this->profiles);
    }

    /** @return \ArrayIterator<int, AffectedProfile> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->profiles);
    }
}
