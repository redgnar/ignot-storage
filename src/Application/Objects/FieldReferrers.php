<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectIds;
use App\Domain\Types\TypeName;

/** The first of the objects of one type that point at an object with one field. */
final readonly class FieldReferrers
{
    public function __construct(public TypeName $type, public LocatedField $field, public ObjectIds $ids) {}
}
