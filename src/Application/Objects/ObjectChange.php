<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;

/** That an object changed, and not what it holds since. */
final readonly class ObjectChange
{
    public function __construct(
        public ChangeNumber $number,
        public ChangeOperation $operation,
        public ObjectId $id,
        public RevisionNumber $revision,
        public \DateTimeImmutable $at,
    ) {}
}
