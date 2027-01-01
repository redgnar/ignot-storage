<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Port;

use App\Application\Diagnostics\CountedShapes;
use App\Domain\Types\Type;

/** What was counted of lists, to be read. */
interface ListCounts
{
    /** Of the version the type has now. */
    public function of(Type $type, \DateTimeImmutable $usedSince): CountedShapes;
}
