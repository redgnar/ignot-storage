<?php

declare(strict_types=1);

namespace App\Application\Objects\Port;

use App\Application\Objects\DeletionChanges;
use App\Application\Objects\DeletionId;
use App\Application\Objects\PastChanges;
use App\Application\Objects\PastDeletion;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** Which changes belong to one deletion. It knows ids and revisions, and nothing of any content. */
interface DeletionMemory
{
    public function nextId(): DeletionId;

    /** Belongs in the transaction of the deletion, after its objects are saved. */
    public function remember(DeletionChanges $changes): void;

    /** @return PastDeletion|null the last one that deleted the object and is remembered */
    public function last(Type $type, ObjectId $id): ?PastDeletion;

    public function changes(PastDeletion $deletion): PastChanges;
}
