<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;

final readonly class RestoreRevisionRequest
{
    public function __construct(
        public ObjectId $id,
        public RevisionNumber $revision,
        public CallerIdentity $caller,
        public ?ExpectedRevision $expected,
    ) {}
}
