<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** Which content of a revision is meant. */
enum RevisionContent: string
{
    case AsWritten = 'written';

    /** What a migration made of it, when somebody changed the object afterwards. */
    case Migrated = 'migrated';
}
