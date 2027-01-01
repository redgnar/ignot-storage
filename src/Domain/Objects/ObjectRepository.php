<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Type;

/** Every method belongs in one transaction: what find() read stays as it is until its end. */
interface ObjectRepository
{
    /** Also one that is deleted. */
    public function find(Type $type, ObjectId $id): ?DataObject;

    /**
     * Locks what find() would, all at once and in one order.
     *
     * @param bool $toDelete whether nothing may start to point at the objects either
     */
    public function lock(Type $type, ObjectIds $ids, bool $toDelete): void;

    /** Writes what happened to the object since it was found or created. */
    public function save(Type $type, DataObject $object): void;

    /**
     * As save(), one after another. Each new object can be pointed at from the beginning, and the changes are numbered
     * at the end, because the other writers of a type wait from there on.
     *
     * @return int how many of them were changed
     */
    public function saveAll(ChangedObjects $objects): int;
}
