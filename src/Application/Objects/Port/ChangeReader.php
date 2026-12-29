<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\ObjectChanges;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Type;

interface ChangeReader
{
    /**
     * The number of the newest change of a type, null before the first one.
     *
     * @phpstan-impure
     */
    public function newest(Type $type): ?ChangeNumber;

    /**
     * Oldest first.
     *
     * @param ChangeNumber|null $after null to start from the first one
     */
    public function list(Type $type, PageSize $size, ?ChangeNumber $after): ObjectChanges;
}
