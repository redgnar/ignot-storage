<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectViews;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;

/** Every read of it is of one moment. */
interface ObjectSnapshot
{
    /**
     * @throws QueryNotValid when there is too much to be read at once
     * @throws ReadInterrupted
     */
    public function read(ObjectQuery $query): ObjectViews;

    /**
     * Those of the objects that are there, in no order.
     *
     * @throws QueryNotValid when there is too much to be read at once
     * @throws ReadInterrupted
     */
    public function objects(Type $type, Fields $fields, ObjectIds $ids): ObjectViews;

    /**
     * The first objects that depend on each of the owners, by their ids.
     *
     * @param Type $type one whose objects have an owner
     * @param int $each how many of each owner
     *
     * @return iterable<ObjectId, ObjectIds> by their owner, without those that have none
     *
     * @throws ReadInterrupted
     */
    public function firstDependents(Type $type, ObjectIds $owners, int $each): iterable;
}
