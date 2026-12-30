<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\PointingField;
use App\Domain\Objects\ObjectIds;

interface ReferrerReader extends PointingFieldReader
{
    /** The first of the objects that point at some of the targets with the field. */
    public function pointing(PointingField $field, ObjectIds $targets, int $limit): ObjectIds;

    /**
     * The first of the objects whose owner is, or was until they were deleted, one of those given.
     *
     * @param PointingField $field one that cascades
     * @param bool $deletedToo also those that are deleted but not erased
     */
    public function dependents(PointingField $field, ObjectIds $owners, bool $deletedToo, int $limit): ObjectIds;
}
