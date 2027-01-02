<?php

declare(strict_types=1);

namespace App\Application\Files;

/** @implements \IteratorAggregate<int, FileClaim> */
final readonly class FileClaims implements \IteratorAggregate
{
    /** @var list<FileClaim> */
    private array $claims;

    public function __construct(FileClaim ...$claims)
    {
        $this->claims = array_values($claims);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->claims);
    }
}
