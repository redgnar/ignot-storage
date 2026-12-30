<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\PointingFields;
use App\Domain\Types\TypeName;

interface PointingFieldReader
{
    /** Every field that points at a type. */
    public function fields(TypeName $target): PointingFields;
}
