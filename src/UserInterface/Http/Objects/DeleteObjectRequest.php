<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;

final readonly class DeleteObjectRequest
{
    public function __construct(
        public ObjectId $id,
        public CallerIdentity $caller,
        public ?ExpectedRevision $expected,
    ) {}
}
