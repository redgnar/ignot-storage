<?php

declare(strict_types=1);

namespace App\Tests\Conformance;

use App\Application\Objects\DeletionChanges;
use App\Application\Objects\DeletionId;
use App\Application\Objects\PastChanges;
use App\Application\Objects\PastDeletion;
use App\Application\Objects\Port\DeletionMemory;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;

/** Somebody else does something as soon as it was asked what a deletion did. */
final readonly class HookedMemory implements DeletionMemory
{
    /** @param \Closure(): void $meanwhile */
    public function __construct(private DeletionMemory $memory, private \Closure $meanwhile) {}

    public function nextId(): DeletionId
    {
        return $this->memory->nextId();
    }

    public function remember(DeletionChanges $changes): void
    {
        $this->memory->remember($changes);
    }

    public function last(Type $type, ObjectId $id): ?PastDeletion
    {
        return $this->memory->last($type, $id);
    }

    public function changes(PastDeletion $deletion): PastChanges
    {
        $changes = $this->memory->changes($deletion);
        ($this->meanwhile)();

        return $changes;
    }
}
