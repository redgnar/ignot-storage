<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\TypeName;

/** The objects of one type can point at those of another. */
final readonly class TypeLink
{
    public function __construct(public TypeName $from, public TypeName $to) {}
}
