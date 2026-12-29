<?php

declare(strict_types=1);

namespace App\Domain\Types;

enum TypeState: string
{
    /** Its table may be missing or incomplete. */
    case Creating = 'creating';
    case Active = 'active';
}
