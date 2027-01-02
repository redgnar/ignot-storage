<?php

declare(strict_types=1);

namespace App\Domain\Access;

final readonly class Permission
{
    /** @param RowFilter|null $filter the objects it is for, beside the filter of the whole type. Null for all of those */
    public function __construct(public ?RowFilter $filter = null) {}
}
