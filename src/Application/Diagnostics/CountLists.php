<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Port\ListStatistics;
use App\Application\Diagnostics\Shape\ListShape;
use App\Application\Metrics\MeasuredList;
use Psr\Clock\ClockInterface;

/** Keeps its counts from one request to the next on purpose, and writes them down together. */
final class CountLists
{
    /** In seconds. */
    public const int PAUSE = 30;

    /** How many shapes a worker counts at once, of all types. */
    public const int MOST = 300;

    /** How many shapes of a type are kept, and for how long. */
    public const int MOST_OF_A_TYPE = 200;

    public const int DAYS = 30;

    /** @var array<string, ListTally> */
    private array $tallies = [];

    /** @var array<string, int> how good a reason there is to keep each of them */
    private array $weights = [];

    /** @var array<string, ListTally> by type and major version, the last one that had to go */
    private array $leftOut = [];

    private ?\DateTimeImmutable $wrote = null;

    public function __construct(private readonly ListStatistics $statistics, private readonly ClockInterface $clock) {}

    /** @param MeasuredList|null $list null for a request that read none: what was counted before may be due */
    public function __invoke(?MeasuredList $list): void
    {
        $now = $this->clock->now();

        if ($list !== null) {
            $type = $list->query->type;
            $this->count(ListTally::one($type->id, $type->version->major, ListShape::of($list->query), (int) ($list->seconds * 1_000_000), $now));
        }

        // The first one is written at once: in development a worker answers no second request.
        if ($this->tallies === [] || ($this->wrote !== null && $now->getTimestamp() - $this->wrote->getTimestamp() < self::PAUSE)) {
            return;
        }

        // Also when it fails: then they wait for the next time.
        $this->wrote = $now;

        if (!$this->statistics->add(new ListTallies(...array_values($this->tallies)), new ListTallies(...array_values($this->leftOut)))) {
            return;
        }

        $this->tallies = $this->weights = $this->leftOut = [];
        $this->statistics->tidy($now, self::DAYS, self::MOST_OF_A_TYPE);
    }

    /** A new shape takes the place of the lightest and its weight, so that no number of rare ones drives a frequent one out. */
    private function count(ListTally $tally): void
    {
        $key = $tally->key();
        $weight = $this->weights[$key] ?? 0;

        if (!isset($this->tallies[$key]) && $this->weights !== [] && \count($this->tallies) >= self::MOST) {
            $weight = min($this->weights);
            $lightest = (string) array_search($weight, $this->weights, true);
            $gone = $this->tallies[$lightest];
            $of = $gone->type->value . ' ' . $gone->major->value;
            $this->leftOut[$of] = isset($this->leftOut[$of]) && $this->leftOut[$of]->last > $gone->last ? $this->leftOut[$of] : $gone;
            unset($this->tallies[$lightest], $this->weights[$lightest]);
        }

        $this->weights[$key] = $weight + 1;
        $this->tallies[$key] = isset($this->tallies[$key]) ? $this->tallies[$key]->and($tally) : $tally;
    }
}
