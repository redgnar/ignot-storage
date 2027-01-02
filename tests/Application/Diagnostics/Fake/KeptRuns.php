<?php

declare(strict_types=1);

namespace App\Tests\Application\Diagnostics\Fake;

use App\Application\Diagnostics\CommandRun;
use App\Application\Diagnostics\Port\CommandRuns;
use App\Application\Diagnostics\StoreCommand;

final class KeptRuns implements CommandRuns
{
    /** @var array<string, CommandRun> */
    public array $runs = [];

    public int $kept = 0;

    public bool $breaks = false;

    public function last(StoreCommand $command): ?CommandRun
    {
        return $this->runs[$command->value] ?? null;
    }

    public function keep(StoreCommand $command, CommandRun $run): void
    {
        if ($this->breaks) {
            throw new \RuntimeException('The database is away.');
        }

        $this->runs[$command->value] = $run;
        ++$this->kept;
    }
}
