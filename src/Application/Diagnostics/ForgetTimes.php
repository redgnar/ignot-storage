<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Port\ListStatistics;
use App\Domain\Types\Type;
use Psr\Clock\ClockInterface;

/** When the lookups of a type change, how long its lists took until now says nothing any more. */
final readonly class ForgetTimes
{
    public function __construct(private ListStatistics $statistics, private ClockInterface $clock) {}

    public function __invoke(Type $type): void
    {
        $this->statistics->forgetTimes($type, $this->clock->now());
    }
}
