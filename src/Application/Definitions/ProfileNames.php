<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Access\ProfileName;

/** @implements \IteratorAggregate<int, ProfileName> */
final readonly class ProfileNames implements \Countable, \IteratorAggregate
{
    /** @var list<ProfileName> */
    private array $names;

    public function __construct(ProfileName ...$names)
    {
        $this->names = array_values($names);
    }

    public function count(): int
    {
        return \count($this->names);
    }

    /** @return \ArrayIterator<int, ProfileName> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->names);
    }
}
