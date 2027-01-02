<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

/** What somebody has to run regularly. */
enum StoreCommand: string
{
    case RefreshTables = 'app:tables:refresh';
    case CheckTypes = 'app:types:check';
    case RunMigrations = 'app:migrations:run';
    case PurgeFiles = 'app:files:purge';
    case CheckFiles = 'app:files:check';
    case PurgeAccessTokens = 'app:access-tokens:purge';
    case MeasureUpkeep = 'app:metrics:upkeep';

    /** How long it may not have run: one that is due once a day may miss a day, and one that is due every few minutes some of them. */
    public function longestPause(): string
    {
        return match ($this) {
            self::RefreshTables, self::CheckTypes, self::CheckFiles, self::PurgeAccessTokens => '2 days',
            self::PurgeFiles => '1 hour',
            self::RunMigrations, self::MeasureUpkeep => '10 minutes',
        };
    }
}
