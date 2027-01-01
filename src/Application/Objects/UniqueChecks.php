<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\TypeDefinition;
use App\Domain\Types\UniqueFields;

/** @implements \IteratorAggregate<int, UniqueCheck> */
final readonly class UniqueChecks implements \IteratorAggregate
{
    /** @var list<UniqueCheck> */
    private array $checks;

    public function __construct(UniqueCheck ...$checks)
    {
        $this->checks = array_values($checks);
    }

    public static function of(TypeDefinition $definition): self
    {
        return new self(...array_map(static fn(UniqueFields $fields): UniqueCheck => new UniqueCheck($fields), iterator_to_array($definition->unique, false)));
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->checks);
    }
}
