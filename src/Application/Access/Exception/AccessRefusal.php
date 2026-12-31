<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\ProfileName;

interface AccessRefusal extends \Throwable
{
    public RefusalReason $reason { get; }

    /** Null when it is not known. */
    public ?ProfileName $profile { get; }
}
