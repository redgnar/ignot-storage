<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Field\FieldPath;

/** A field of which more is seen than before. */
final readonly class WidenedField
{
    public function __construct(public FieldPath $field, public Visibility $before, public Visibility $now) {}
}
