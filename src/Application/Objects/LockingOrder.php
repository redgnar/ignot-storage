<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\TypeLinkReader;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/**
 * The one order in which objects are locked, so that two writers cannot wait for each other: an object before what it
 * points at, as a single write does, and those of one type by their ids.
 */
final readonly class LockingOrder
{
    public function __construct(private TypeLinkReader $links) {}

    /** @return list<TypeName> */
    public function of(TypeNames $types): array
    {
        return \count($types) > 1 ? $this->links->links()->referringFirst($types) : iterator_to_array($types, false);
    }
}
