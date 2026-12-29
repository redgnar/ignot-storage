<?php

declare(strict_types=1);

namespace App\Domain\Objects\Event;

use App\Domain\Objects\ObjectRevision;

final readonly class RevisionKept implements ObjectEvent
{
    public function __construct(public ObjectRevision $revision) {}
}
