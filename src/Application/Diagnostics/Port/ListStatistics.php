<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Port;

use App\Application\Diagnostics\ListTallies;
use App\Domain\Types\Type;

/** What was counted of lists, by all workers together. */
interface ListStatistics
{
    /**
     * All of them or none. It waits for others only for a moment.
     *
     * @param ListTallies $leftOut one of each version of a type of which shapes had to go
     *
     * @return bool false when that was not enough
     */
    public function add(ListTallies $tallies, ListTallies $leftOut): bool;

    /** How long the lists of the type took until now, but not that they were asked for. */
    public function forgetTimes(Type $type, \DateTimeImmutable $now): void;

    /**
     * Forgets the shapes nobody uses any more, and those of a former major version. What is counted for long fades.
     *
     * @param int $days how long a shape stays after its last use
     * @param int $most how many shapes of a type stay: a frequent one among them, however many others there are
     */
    public function tidy(\DateTimeImmutable $now, int $days, int $most): void;
}
