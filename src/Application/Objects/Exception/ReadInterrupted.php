<?php

declare(strict_types=1);

namespace App\Application\Objects\Exception;

final class ReadInterrupted extends \RuntimeException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct('The list took too long to read. A narrower filter, or an order by the field it is about, may help.', previous: $previous);
    }
}
