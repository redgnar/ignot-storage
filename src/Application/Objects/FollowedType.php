<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\TypeName;

final readonly class FollowedType
{
    /** @param ChangePosition|null $last its newest change, null before the first one */
    public function __construct(public TypeName $name, public ?ChangePosition $last) {}
}
