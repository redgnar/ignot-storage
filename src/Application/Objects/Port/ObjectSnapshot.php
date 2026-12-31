<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Access\VisibleType;
use App\Application\Objects\DependentIds;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Domain\Files\FileIds;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Type;

/** Every read of it is of one moment, and of what a VisibleType shows only. */
interface ObjectSnapshot
{
    /**
     * @throws QueryNotValid when there is too much to be read at once
     * @throws ReadInterrupted
     */
    public function read(ObjectQuery $query): ObjectViews;

    /**
     * The ids of what read() finds, without the rest of the objects.
     *
     * @throws ReadInterrupted
     */
    public function ids(ObjectQuery $query): ObjectIds;

    /**
     * The ids of the first objects that depend on each of the owners.
     *
     * @param VisibleType $type one whose objects have an owner
     * @param int $each how many of each owner
     *
     * @throws ReadInterrupted
     */
    public function firstDependents(VisibleType $type, ObjectIds $owners, int $each): DependentIds;

    /** @throws ReadInterrupted */
    public function files(Type $type, FileIds $ids): StoredFiles;
}
