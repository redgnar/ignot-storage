<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectIds;

/** The first of the objects that point at an object with one field. */
final readonly class FieldReferrers
{
    public function __construct(public PointingField $field, public ObjectIds $ids) {}

    /** Why they keep an object from being deleted. */
    public function message(): string
    {
        return \sprintf('Objects of the type "%s" point at it, or at what would be deleted with it, with "%s".', $this->field->type->definition->name->value, $this->field->field->path());
    }
}
