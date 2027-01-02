<?php

declare(strict_types=1);

namespace App\Application\Definitions\Exception;

use Ingot\Error\ErrorReport;

final class DefinitionsNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The definitions are not valid: %d finding(s).', \count($findings)));
    }
}
