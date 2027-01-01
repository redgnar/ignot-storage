<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

/**
 * The lists of one type.
 *
 * @implements \IteratorAggregate<int, CountedShape>
 */
final readonly class CountedShapes implements \IteratorAggregate
{
    /** @var list<CountedShape> */
    private array $shapes;

    /**
     * @param \DateTimeImmutable|null $since when counting began, null when no list was ever counted
     * @param \DateTimeImmutable|null $leftOut when there were last more shapes than are kept
     * @param \DateTimeImmutable|null $timedSince when the lookups changed: no time is from before
     */
    public function __construct(public ?\DateTimeImmutable $since = null, public ?\DateTimeImmutable $leftOut = null, public ?\DateTimeImmutable $timedSince = null, CountedShape ...$shapes)
    {
        $this->shapes = array_values($shapes);
    }

    /** @return \ArrayIterator<int, CountedShape> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->shapes);
    }
}
