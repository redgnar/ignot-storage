<?php

declare(strict_types=1);

namespace App\Domain\Objects\Exception;

use Ingot\Error\ErrorReport;

final class ObjectNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The object is not valid: %d finding(s).', \count($findings)));
    }
}
