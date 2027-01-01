<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Port\CommandRuns;
use Psr\Clock\ClockInterface;

/** Leaves the time of a run behind. */
final class NoteRun
{
    /** In seconds, for a command that goes on running. */
    private const int PAUSE = 60;

    private ?\DateTimeImmutable $noted = null;

    public function __construct(private readonly CommandRuns $runs, private readonly ClockInterface $clock) {}

    public function __invoke(StoreCommand $command, bool $hasFailed): void
    {
        $this->noted = $this->clock->now();

        try {
            $this->runs->keep($command, new CommandRun($this->noted, $hasFailed));
        } catch (\Exception) {
            // What the command is for matters more.
        }
    }

    /** To be called often. */
    public function whileRunning(StoreCommand $command, bool $hasFailed): void
    {
        if ($this->noted === null || $this->clock->now()->getTimestamp() - $this->noted->getTimestamp() >= self::PAUSE) {
            $this($command, $hasFailed);
        }
    }
}
