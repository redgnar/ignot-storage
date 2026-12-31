<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Exception;

use Ingot\Error\ErrorReport;

final class MigrationNotValid extends \DomainException
{
    public function __construct(public readonly ErrorReport $findings)
    {
        parent::__construct(\sprintf('The migration is not valid: %d finding(s).', \count($findings)));
    }
}
