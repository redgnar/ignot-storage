<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Type;

/** Every method belongs in one transaction: what find() read stays as it is until its end. */
interface ObjectRepository
{
    /** Also one that is deleted. */
    public function find(Type $type, ObjectId $id): ?DataObject;

    /** Like find(), and until the end of the transaction nothing can start to point at the object. */
    public function findToDelete(Type $type, ObjectId $id): ?DataObject;

    /** Locks what find() or findToDelete() would, all at once and in one order. */
    public function lock(Type $type, ObjectIds $ids, bool $toDelete): void;

    /** Writes what happened to the object since it was found or created. */
    public function save(Type $type, DataObject $object): void;
}
