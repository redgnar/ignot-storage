<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Types\Field\FieldPath;

/** The field goes, with its values. */
final readonly class RemoveStep implements Step
{
    public function __construct(public FieldPath $field) {}
}
