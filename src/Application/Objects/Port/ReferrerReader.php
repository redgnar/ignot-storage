<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\ObjectReferrers;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

interface ReferrerReader
{
    public function of(TypeName $type, ObjectId $id): ObjectReferrers;
}
