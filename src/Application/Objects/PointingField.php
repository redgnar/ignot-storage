<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Type;

/** A field with which the objects of a type point at those of another. */
final readonly class PointingField
{
    public function __construct(public Type $type, public LocatedField $field, public OnDelete $onDelete) {}
}
