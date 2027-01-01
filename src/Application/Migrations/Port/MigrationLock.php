<?php

declare(strict_types=1);

namespace App\Application\Migrations\Port;

use App\Domain\Types\TypeName;

/** Lets one process at a time work on the migrations of a type. It is free again when the process or its connection dies. */
interface MigrationLock
{
    /** @return bool false when somebody else has it. Nobody waits for it */
    public function take(TypeName $type): bool;

    public function release(TypeName $type): void;
}
