<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

final class DecimalField extends Field
{
    public private(set) DecimalPrecision $precision;

    public private(set) DecimalScale $scale;
}
