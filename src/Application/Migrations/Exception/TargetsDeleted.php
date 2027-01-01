<?php

declare(strict_types=1);

namespace App\Application\Migrations\Exception;

use App\Application\Migrations\FailedObjects;

/** Undoes a switch that has begun. */
final class TargetsDeleted extends \RuntimeException
{
    public function __construct(public readonly FailedObjects $objects)
    {
        parent::__construct('Objects were deleted that others would point at.');
    }
}
