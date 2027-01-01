<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/** The deleted objects whose types no longer say what they depended on. An erasure of the owner reaches them, and what depends on them. */
interface FormerOwnerReader
{
    /** The types with such objects of the given owners. Their definitions cannot change until the transaction ends. */
    public function heldTypes(TypeName $ownerType, ObjectIds $owners): TypeNames;

    /** The first of those that depended on one of the owners, and are not erased. */
    public function dependents(Type $type, TypeName $ownerType, ObjectIds $owners, int $limit): ObjectIds;
}
