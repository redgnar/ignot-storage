<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\RestoreFindings;

/** Nothing of it was restored. */
final class RestoringRefused extends \RuntimeException
{
    public function __construct(public readonly RestoreFindings $findings)
    {
        parent::__construct(\sprintf('Nothing is restored: %d finding(s). Each is about one object and the content it would have.', \count($findings)));
    }
}
