<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\ObjectPresence;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

interface ObjectRegistry
{
    public function presence(Type $type, ObjectId $id): ObjectPresence;
}
