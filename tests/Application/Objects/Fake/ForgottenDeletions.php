<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Application\Objects\DeletionChange;
use App\Application\Objects\DeletionChanges;
use App\Application\Objects\DeletionId;
use App\Application\Objects\PastChanges;
use App\Application\Objects\PastDeletion;
use App\Application\Objects\Port\DeletionMemory;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** Nothing that is tested with it asks later what it was told. */
final class ForgottenDeletions implements DeletionMemory
{
    /** @var list<DeletionChange> */
    public array $changes = [];

    private int $last = 0;

    public function nextId(): DeletionId
    {
        return new DeletionId((string) ++$this->last);
    }

    public function remember(DeletionChanges $changes): void
    {
        array_push($this->changes, ...iterator_to_array($changes, false));
    }

    public function last(Type $type, ObjectId $id): ?PastDeletion
    {
        return null;
    }

    public function changes(PastDeletion $deletion): PastChanges
    {
        return new PastChanges();
    }
}
