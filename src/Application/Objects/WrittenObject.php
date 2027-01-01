<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\RevisionNumber;

final readonly class WrittenObject
{
    /** @param RevisionNumber $revision the one the object is at after the write */
    public function __construct(public ObjectKey $key, public RevisionNumber $revision) {}
}
