<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;

/** Says that a field with another name, or in another place, is the same one. */
final readonly class FieldRename
{
    public function __construct(public FieldPath $from, public FieldPath $to) {}
}
