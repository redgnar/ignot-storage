<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

/** @implements \IteratorAggregate<int, Difference> */
final readonly class Differences implements \Countable, \IteratorAggregate
{
    /** @var list<Difference> */
    private array $differences;

    public function __construct(Difference ...$differences)
    {
        $this->differences = array_values($differences);
    }

    public function needingMigration(): self
    {
        return new self(...array_filter($this->differences, static fn(Difference $one): bool => $one->kind->needsMigration()));
    }

    public function makeAVersion(): bool
    {
        return array_any($this->differences, static fn(Difference $one): bool => $one->kind->makesAVersion());
    }

    /** One for each of those that need a migration. */
    public function findings(): ErrorReport
    {
        return ErrorReport::of(...array_map(static fn(Difference $one): MappingError => $one->finding(), $this->needingMigration()->differences));
    }

    public function count(): int
    {
        return \count($this->differences);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->differences);
    }
}
