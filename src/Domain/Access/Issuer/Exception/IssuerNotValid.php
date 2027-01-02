<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer\Exception;

use Ingot\Error\ErrorReport;

final class IssuerNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The issuer is not valid: %d finding(s).', \count($findings)));
    }
}
