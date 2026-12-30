<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;

/** Which objects depend on which. */
final class DependentIds
{
    /** @var array<string, list<ObjectId>> by the id of their owner */
    private array $ids = [];

    public function add(ObjectId $owner, ObjectId $dependent): void
    {
        $this->ids[$owner->value][] = $dependent;
    }

    public function of(ObjectId $owner): ObjectIds
    {
        return new ObjectIds(...$this->ids[$owner->value] ?? []);
    }
}
