<?php

declare(strict_types=1);

namespace App\Application\Objects;

/**
 * What points at an object, without the object itself.
 *
 * @implements \IteratorAggregate<array-key, FieldReferrers>
 */
final readonly class ObjectReferrers implements \Countable, \IteratorAggregate
{
    /** How many objects are named for each field. */
    public const int NAMED = 10;

    /** @var array<FieldReferrers> */
    private array $fields;

    public function __construct(FieldReferrers ...$fields)
    {
        $this->fields = $fields;
    }

    /** How many fields. */
    public function count(): int
    {
        return \count($this->fields);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }
}
