<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;

/** The field has another name in the same place. */
final readonly class RenameStep implements Step
{
    public function __construct(public FieldPath $from, public FieldPath $to) {}
}
