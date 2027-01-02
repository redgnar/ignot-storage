<?php

declare(strict_types=1);

namespace App\Application\Definitions;

/** @implements \IteratorAggregate<int, StoredType|StoredProfile> */
final readonly class StoredDefinitions implements \IteratorAggregate
{
    /** @var list<StoredType|StoredProfile> */
    private array $definitions;

    public function __construct(StoredType|StoredProfile ...$definitions)
    {
        $this->definitions = array_values($definitions);
    }

    /** @return \ArrayIterator<int, StoredType|StoredProfile> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->definitions);
    }
}
