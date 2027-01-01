<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;

/** The field goes into a structure, out of one, or from one to another. */
final readonly class MoveStep implements Step
{
    public function __construct(public FieldPath $from, public FieldPath $to) {}
}
