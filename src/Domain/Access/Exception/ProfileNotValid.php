<?php

declare(strict_types=1);

namespace App\Domain\Access\Exception;

use Ingot\Error\ErrorReport;

final class ProfileNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The profile is not valid: %d finding(s).', \count($findings)));
    }
}
