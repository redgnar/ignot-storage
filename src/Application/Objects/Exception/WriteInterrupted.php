<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

final class WriteInterrupted extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Another write is in the way. Try again in a moment.', previous: $previous);
    }
}
