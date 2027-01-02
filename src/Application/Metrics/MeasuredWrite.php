<?php

declare(strict_types=1);

namespace App\Application\Metrics;

final readonly class MeasuredWrite
{
    /**
     * @param float $secondsAtLocks in queries that ask for a lock, which is the waiting for others and a little more
     * @param int $repeats how often it was run again
     * @param int $abandoned how often it was given up
     */
    public function __construct(public float $secondsAtLocks, public int $repeats, public int $abandoned) {}
}
