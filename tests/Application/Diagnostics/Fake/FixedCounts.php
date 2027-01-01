<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Fake;

use App\Application\Diagnostics\CountedShapes;
use App\Application\Diagnostics\Port\ListCounts;
use App\Domain\Types\Type;

final class FixedCounts implements ListCounts
{
    public CountedShapes $shapes;

    public ?\DateTimeImmutable $usedSince = null;

    public function of(Type $type, \DateTimeImmutable $usedSince): CountedShapes
    {
        $this->usedSince = $usedSince;

        return $this->shapes;
    }
}
