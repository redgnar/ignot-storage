<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Application\Objects\LocatedField;
use App\Domain\Access\ParameterName;

/** A comparison of a field with a value that is given later. */
final readonly class ParameterUse
{
    public function __construct(public ParameterName $parameter, public LocatedField $field) {}
}
