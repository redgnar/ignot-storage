<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Objects\ObjectId;

final readonly class FailedObjectPage
{
    /** @param ObjectId|null $next what the next page begins after, null on the last one */
    public function __construct(public FailedObjects $objects, public ?ObjectId $next) {}
}
