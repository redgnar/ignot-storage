<?php

declare(strict_types=1);

namespace ContractRegister\Store;

use ContractRegister\Register\ContractShape;

/**
 * Objects that do not point at each other, so that they can be written in any order.
 *
 * @implements \IteratorAggregate<int, NewObject>
 */
final readonly class Batch implements \Countable, \IteratorAggregate
{
    /** @var list<NewObject> */
    private array $objects;

    public function __construct(NewObject ...$objects)
    {
        $this->objects = array_values($objects);
    }

    public function at(int $number): NewObject
    {
        return $this->objects[$number] ?? throw new \OutOfRangeException(\sprintf('No object %d in the batch.', $number));
    }

    /** With each contract in the fields it has in the store. */
    public function fitting(ContractShape $contract): self
    {
        return new self(...array_map(
            static fn(NewObject $one): NewObject => $one->type === ObjectType::Contract ? new NewObject($one->type, $one->id, $contract->fit($one->content)) : $one,
            $this->objects,
        ));
    }

    /** @return list<self> with at most so many objects each */
    public function parts(int $size): array
    {
        return array_map(static fn(array $part): self => new self(...$part), array_chunk($this->objects, max(1, $size)));
    }

    public function count(): int
    {
        return \count($this->objects);
    }

    /** @return \Iterator<int, NewObject> */
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->objects);
    }
}
