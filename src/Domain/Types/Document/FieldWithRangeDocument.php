<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Value\OrderedValue;

abstract class FieldWithRangeDocument extends FieldDocument
{
    /** @throws ValueNotValid when the field could not have that value */
    abstract public function lowest(): ?OrderedValue;

    /** @throws ValueNotValid when the field could not have that value */
    abstract public function highest(): ?OrderedValue;
}
