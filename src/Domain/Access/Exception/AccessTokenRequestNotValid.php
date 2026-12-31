<?php

declare(strict_types=1);

namespace App\Domain\Access\Exception;

use Ingot\Error\ErrorReport;

final class AccessTokenRequestNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The request for an access token is not valid: %d finding(s).', \count($findings)));
    }
}
