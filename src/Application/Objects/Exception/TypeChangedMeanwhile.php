<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

final class TypeChangedMeanwhile extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('A type was changed while its objects were read or written. Try again.', previous: $previous);
    }
}
