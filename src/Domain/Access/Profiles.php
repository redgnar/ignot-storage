<?php

declare(strict_types=1);

namespace App\Domain\Access;

/** @implements \IteratorAggregate<int, Profile> */
final readonly class Profiles implements \IteratorAggregate
{
    /** @var list<Profile> */
    private array $profiles;

    public function __construct(Profile ...$profiles)
    {
        $this->profiles = array_values($profiles);
    }

    /** @return \ArrayIterator<int, Profile> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->profiles);
    }
}
