<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

/** What becomes of an object whose value does not fit any more. */
enum OnError: string
{
    /** It does not pass. */
    case Reject = 'reject';

    /** It passes without the value. */
    case Null = 'null';
}
