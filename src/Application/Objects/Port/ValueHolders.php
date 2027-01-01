<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\TakenValues;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** Whoever writes at the same moment may not be seen yet. The save itself refuses a value that two objects would have. */
interface ValueHolders
{
    /** @return TakenValues what other objects have of this content, and the type allows to one of them only */
    public function of(Type $type, ObjectId $id, ObjectContent $content): TakenValues;
}
