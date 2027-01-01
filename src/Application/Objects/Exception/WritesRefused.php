<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

use App\Application\Objects\WriteFinding;
use App\Application\Objects\WriteFindings;

/** Nothing of them was written. */
final class WritesRefused extends \RuntimeException
{
    public function __construct(public readonly WriteFindings $findings)
    {
        parent::__construct(\sprintf('The writes are refused, all of them: %d finding(s).', \count($findings)));
    }

    /** Whether the request could succeed as it is when something else is stored. */
    public function isOfTheStore(): bool
    {
        return array_all(iterator_to_array($this->findings), static fn(WriteFinding $finding): bool => $finding->isOfTheStore);
    }
}
