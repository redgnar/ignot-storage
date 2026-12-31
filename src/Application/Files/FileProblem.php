<?php

declare(strict_types=1);

namespace App\Application\Files;

enum FileProblem
{
    /** No object has named it yet. That happens now and then. */
    case Unclaimed;
    /** The purge should have removed it. */
    case RemovalOverdue;
    case BytesMissing;
    case BytesWithoutRow;

    public function isFailure(): bool
    {
        return $this !== self::Unclaimed;
    }
}
