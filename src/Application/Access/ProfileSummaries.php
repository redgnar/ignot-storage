<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\PageSize;

/** @implements \IteratorAggregate<int, ProfileSummary> */
final readonly class ProfileSummaries implements \Countable, \IteratorAggregate
{
    /** @var list<ProfileSummary> */
    private array $profiles;

    public function __construct(ProfileSummary ...$profiles)
    {
        $this->profiles = array_values($profiles);
    }

    public function first(PageSize $size): self
    {
        return new self(...\array_slice($this->profiles, 0, $size->value));
    }

    public function last(): ?ProfileSummary
    {
        return array_last($this->profiles);
    }

    public function count(): int
    {
        return \count($this->profiles);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->profiles);
    }
}
