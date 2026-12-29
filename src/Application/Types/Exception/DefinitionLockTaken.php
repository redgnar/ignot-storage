<?php

declare(strict_types=1);

namespace App\Application\Types\Exception;

final class DefinitionLockTaken extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Another type is being defined. Try again in a moment.', previous: $previous);
    }
}
