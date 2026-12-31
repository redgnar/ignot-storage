<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

use App\Application\Access\RefusalReason;
use App\Domain\Access\ProfileName;

final class TokenForOneFile extends \RuntimeException implements AccessRefusal
{
    public readonly RefusalReason $reason;

    public function __construct(public readonly ProfileName $profile)
    {
        $this->reason = RefusalReason::TokenForOneFile;
        parent::__construct('This access token opens one file and nothing else.');
    }
}
