<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Value\FieldValue;

final readonly class NamedValue
{
    public function __construct(public FieldName $name, public FieldValue $value) {}
}
