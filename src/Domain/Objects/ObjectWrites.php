<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/** @implements \IteratorAggregate<int, ObjectWrite> in the order they were sent */
final readonly class ObjectWrites implements \IteratorAggregate
{
    public const int MAX = 1000;

    /** @var list<ObjectWrite> */
    private array $writes;

    public function __construct(ObjectWrite ...$writes)
    {
        if ($writes === [] || \count($writes) > self::MAX) {
            throw new ValueNotValid(\sprintf('There are 1 to %d writes at once.', self::MAX));
        }

        $keys = new ObjectKeys(...array_map(static fn(ObjectWrite $write): ObjectKey => new ObjectKey($write->type, $write->id), $writes));

        if (\count($keys) !== \count($writes)) {
            throw new ValueNotValid('Each object is written once.');
        }

        $this->writes = array_values($writes);
    }

    public function types(): TypeNames
    {
        return new TypeNames(...array_map(static fn(ObjectWrite $write): TypeName => $write->type, $this->writes));
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->writes);
    }
}
