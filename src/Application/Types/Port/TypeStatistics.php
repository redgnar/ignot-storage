<?php

declare(strict_types=1);

namespace App\Application\Types\Port;

use App\Domain\Types\Type;

/** What the database knows about the tables of a type, and chooses an index by. */
interface TypeStatistics
{
    public function renew(Type $type): void;
}
