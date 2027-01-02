<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\RowFilter;

final readonly class PermissionDocument
{
    public function __construct(public ?RowFilter $filter = null) {}
}
