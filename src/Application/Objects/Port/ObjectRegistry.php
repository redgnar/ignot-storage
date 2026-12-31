<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\ObjectPresence;
use App\Domain\Objects\ObjectId;

interface ObjectRegistry
{
    /** Where only some objects are visible, any other one was never there, and neither was a deleted one: nothing is left to judge it by. */
    public function presence(VisibleType $type, ObjectId $id): ObjectPresence;
}
