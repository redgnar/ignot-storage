<?php

declare(strict_types=1);

namespace App\Application\Metrics;

/** @implements \IteratorAggregate<int, MigrationMeasure> */
final readonly class MigrationMeasures implements \IteratorAggregate
{
    /** @var list<MigrationMeasure> */
    private array $all;

    public function __construct(MigrationMeasure ...$all)
    {
        $this->all = array_values($all);
    }

    /** @return \ArrayIterator<int, MigrationMeasure> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->all);
    }
}
