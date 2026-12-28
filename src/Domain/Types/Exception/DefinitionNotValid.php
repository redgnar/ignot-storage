<?php

declare(strict_types=1);

namespace App\Domain\Types\Exception;

use Ingot\Error\ErrorReport;

final class DefinitionNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The type definition is not valid: %d finding(s).', \count($findings)));
    }
}
