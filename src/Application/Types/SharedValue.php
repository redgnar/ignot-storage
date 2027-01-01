<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Objects\ObjectIds;
use App\Domain\Types\UniqueFields;

/** Objects that have the same values in fields that would be unique together. */
final readonly class SharedValue
{
    /** How many of the objects are named. */
    public const int NAMED = 10;

    /**
     * @param int $rule the place of the fields in the definition, counted from 0
     * @param int $objects how many have it
     * @param ObjectIds $named the first ones
     */
    public function __construct(public int $rule, public UniqueFields $fields, public int $objects, public ObjectIds $named) {}
}
