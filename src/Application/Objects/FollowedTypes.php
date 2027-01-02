<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\TypeName;

/**
 * One page of them, by name.
 *
 * @implements \IteratorAggregate<int, FollowedType>
 */
final readonly class FollowedTypes implements \IteratorAggregate
{
    /** @var list<FollowedType> */
    private array $types;

    /** @param TypeName|null $next the cursor of the next page, null on the last one */
    public function __construct(public ?TypeName $next, FollowedType ...$types)
    {
        $this->types = array_values($types);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->types);
    }
}
