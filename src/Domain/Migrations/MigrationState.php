<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

enum MigrationState: string
{
    case Waiting = 'waiting';
    case Copying = 'copying';
    /** Every object is copied. What the new tables still miss is built. */
    case Completing = 'completing';
    /** It cannot switch any more, only be abandoned. */
    case Blocked = 'blocked';
    case Switched = 'switched';
    case Abandoned = 'abandoned';
}
