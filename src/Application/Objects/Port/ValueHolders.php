<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\UniqueChecks;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\UniqueFields;

/** Whoever writes at the same moment may not be seen yet. The save itself refuses a value that two objects would have. */
interface ValueHolders
{
    /** Those the save makes at the moment. A change of the type makes them before its definition knows them, and for a while after it forgot them. */
    public function checks(Type $type): UniqueChecks;

    /** @return ObjectId|null the other object that has the same values, and null also when this content misses one of them */
    public function holder(Type $type, ObjectId $id, ObjectContent $content, UniqueFields $fields): ?ObjectId;
}
