<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Domain\Objects\ObjectIds;
use App\Domain\Types\TypeName;

interface ReferenceTargets
{
    /**
     * Those that are found cannot be deleted until the transaction ends.
     *
     * @return ObjectIds the ones that are there
     */
    public function hold(TypeName $type, ObjectIds $ids): ObjectIds;

    /**
     * Nobody waits for it, and it waits for nobody.
     *
     * @return ObjectIds the ones that are there now
     */
    public function there(TypeName $type, ObjectIds $ids): ObjectIds;
}
