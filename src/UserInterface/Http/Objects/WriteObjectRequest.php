<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Application\Objects\ObjectDocument;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;

final readonly class WriteObjectRequest
{
    public const string CALLER_HEADER = 'Caller-Identity';

    public function __construct(
        public ObjectId $id,
        public CallerIdentity $caller,
        public ObjectDocument $document,
    ) {}
}
