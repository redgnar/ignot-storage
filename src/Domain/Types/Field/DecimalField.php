<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

final class DecimalField extends Field
{
    public private(set) Precision $precision;

    public private(set) Scale $scale;
}
