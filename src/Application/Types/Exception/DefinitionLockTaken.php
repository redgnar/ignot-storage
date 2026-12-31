<?php

declare(strict_types=1);

namespace App\Application\Types\Exception;

final class DefinitionLockTaken extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Another type is being defined or changed, or objects of this one, or of one it points at, are read or written for long. Try again in a moment.', previous: $previous);
    }
}
