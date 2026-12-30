<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Field\FieldName;

final readonly class NamedValue
{
    public function __construct(public FieldName $name, public FieldValue $value) {}
}
