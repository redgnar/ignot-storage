<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Objects\Port\FormerOwnerReader;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/** Of types that were never migrated. */
final class NoFormerOwners implements FormerOwnerReader
{
    public function heldTypes(TypeName $ownerType, ObjectIds $owners): TypeNames
    {
        return new TypeNames();
    }

    public function dependents(Type $type, TypeName $ownerType, ObjectIds $owners, int $limit): ObjectIds
    {
        return new ObjectIds();
    }
}
