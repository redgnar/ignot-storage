<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\RevisionNumber;

/** What a deletion did to one object. */
final readonly class DeletionChange
{
    /**
     * @param RevisionNumber $revision the one the change made
     * @param bool $isDeleted false when the object only lost a reference
     * @param ObjectKey|null $owner the one it was deleted with, and null for the one the deletion began with
     */
    public function __construct(public DeletionId $deletion, public ObjectKey $key, public RevisionNumber $revision, public bool $isDeleted, public ?ObjectKey $owner = null) {}
}
