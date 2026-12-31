<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\FieldPath;

final readonly class FieldRule
{
    public function __construct(public FieldPath $field, public Visibility $visibility) {}
}
