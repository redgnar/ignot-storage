<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;

/**
 * Which field of a definition each field of a former one is.
 *
 * @implements \IteratorAggregate<string, FieldPath|null>
 */
final readonly class FieldSuccession implements \IteratorAggregate
{
    /** @param array<string, FieldPath|null> $others by the former paths, null for a field that is gone. The rest stay where they are. */
    public function __construct(private array $others = []) {}

    /** @return FieldPath|null null when it is gone */
    public function of(FieldPath $former): ?FieldPath
    {
        return \array_key_exists($former->value, $this->others) ? $this->others[$former->value] : $former;
    }

    /** What becomes of the fields of the first definition when both have happened. */
    public function followedBy(self $next): self
    {
        return new self(array_map(static fn(?FieldPath $place): ?FieldPath => $place === null ? null : $next->of($place), $this->others) + $next->others);
    }

    /** @return \ArrayIterator<string, FieldPath|null> by the former paths, only those that are not where they were */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->others);
    }
}
