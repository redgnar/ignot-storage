<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeNames;

/** A deletion the store remembers, as one of its objects knows it. */
final readonly class PastDeletion
{
    /**
     * @param RevisionNumber $revision the one it made of that object
     * @param TypeNames $types of all objects it changed
     */
    public function __construct(public DeletionId $id, public RevisionNumber $revision, public TypeNames $types) {}
}
