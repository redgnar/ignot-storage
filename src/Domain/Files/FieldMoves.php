<?php

declare(strict_types=1);

namespace App\Domain\Files;

use App\Domain\Types\Field\FieldPath;

/**
 * What becomes of the files of fields that change their place or go.
 *
 * @implements \IteratorAggregate<string, FieldPath|null>
 */
final readonly class FieldMoves implements \Countable, \IteratorAggregate
{
    /** @param array<string, FieldPath|null> $moves by the former paths, null for a field that goes */
    public function __construct(private array $moves) {}

    public function count(): int
    {
        return \count($this->moves);
    }

    /** @return \ArrayIterator<string, FieldPath|null> by the former paths, null for a field that goes */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->moves);
    }
}
