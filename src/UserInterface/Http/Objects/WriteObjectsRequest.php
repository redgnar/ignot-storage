<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Objects;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectWrites;

final readonly class WriteObjectsRequest
{
    public function __construct(public CallerIdentity $caller, public ObjectWrites $writes) {}
}
