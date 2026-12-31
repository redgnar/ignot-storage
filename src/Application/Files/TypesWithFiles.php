<?php

declare(strict_types=1);

namespace App\Application\Files;

use App\Application\Types\ActiveTypes;
use App\Domain\Types\Type;

/** @implements \IteratorAggregate<int, Type> */
final readonly class TypesWithFiles implements \IteratorAggregate
{
    public function __construct(private ActiveTypes $types) {}

    /** @return \Generator<int, Type> */
    public function getIterator(): \Generator
    {
        foreach ($this->types as $type) {
            if ($type->definition->fields->haveFiles()) {
                yield $type;
            }
        }
    }
}
