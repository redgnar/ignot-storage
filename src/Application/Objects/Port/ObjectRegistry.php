<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\ObjectPresence;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;

interface ObjectRegistry
{
    /** Where only some objects are visible, any other one was never there, and neither was a deleted one: nothing is left to judge it by. */
    public function presence(VisibleType $type, ObjectId $id): ObjectPresence;

    /** @return ObjectIds those of them that are there and visible, as the transaction has written them */
    public function visible(VisibleType $type, ObjectIds $ids): ObjectIds;
}
