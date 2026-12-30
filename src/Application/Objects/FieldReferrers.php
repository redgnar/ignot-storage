<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectIds;

/** The first of the objects that point at an object with one field. */
final readonly class FieldReferrers
{
    public function __construct(public PointingField $field, public ObjectIds $ids) {}
}
