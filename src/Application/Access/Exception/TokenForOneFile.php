<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

final class TokenForOneFile extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This access token opens one file and nothing else.');
    }
}
