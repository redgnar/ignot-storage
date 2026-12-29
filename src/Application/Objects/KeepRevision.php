<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** What the caller of a write wants with the state it leaves behind. */
enum KeepRevision
{
    /** Kept when the type is versioned. */
    case ByDefault;

    /** Refused when the type is not versioned. */
    case Yes;

    case No;
}
