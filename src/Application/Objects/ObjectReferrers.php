<?php

declare(strict_types=1);

namespace App\Application\Objects;

/**
 * What points at an object, without the object itself.
 *
 * @implements \IteratorAggregate<array-key, FieldReferrers>
 */
final readonly class ObjectReferrers implements \IteratorAggregate
{
    /** How many objects are named for each field. */
    public const int NAMED = 10;

    /** @var array<FieldReferrers> */
    private array $fields;

    public function __construct(FieldReferrers ...$fields)
    {
        $this->fields = $fields;
    }

    public function areNone(): bool
    {
        return $this->fields === [];
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }
}
