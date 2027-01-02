<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

enum TroubleKind: string
{
    case NotRun = 'command_does_not_run';
    case RunFailed = 'command_failed';
    case MigrationBlocked = 'migration_blocked';
    case MigrationBreaksOff = 'migration_breaks_off';
}
