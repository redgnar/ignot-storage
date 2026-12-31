<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\TypeName;

final readonly class RefreshedType
{
    public function __construct(public TypeName $name, public float $seconds) {}
}
