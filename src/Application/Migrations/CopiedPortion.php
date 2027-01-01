<?php

declare(strict_types=1);

namespace App\Application\Migrations;

use App\Domain\Migrations\EmptiedFields;
use App\Domain\Objects\ObjectId;

final readonly class CopiedPortion
{
    /** @param ObjectId $last the one with the greatest id, whatever became of it */
    public function __construct(public ObjectId $last, public CopiedObjects $passed, public FailedObjects $failed, public EmptiedFields $emptied) {}
}
