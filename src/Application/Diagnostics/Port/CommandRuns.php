<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Port;

use App\Application\Diagnostics\CommandRun;
use App\Application\Diagnostics\StoreCommand;

/** When each command of the store ran last. */
interface CommandRuns
{
    public function last(StoreCommand $command): ?CommandRun;

    public function keep(StoreCommand $command, CommandRun $run): void;
}
