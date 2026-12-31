<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Exception;

use Ingot\Error\ErrorReport;

final class FormulaNotValid extends \DomainException
{
    /** @param ErrorReport $findings each at the formula as a whole */
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The formula is not valid: %d finding(s).', \count($findings)));
    }
}
