<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

/** What the deletion of an object does to those that point at it. */
enum OnDelete: string
{
    /** They keep it. */
    case Refuse = 'refuse';

    /** They lose the reference. */
    case Clear = 'clear';

    /** They depend on it, and are deleted too. */
    case Cascade = 'cascade';
}
