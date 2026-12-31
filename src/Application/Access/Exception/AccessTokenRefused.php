<?php

declare(strict_types=1);

namespace App\Application\Access\Exception;

/** It never says why: whoever tries out tokens would learn which of them once existed. */
final class AccessTokenRefused extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The access token is not valid.');
    }
}
