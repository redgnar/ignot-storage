<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\Description;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;

final readonly class TypeSummary
{
    public function __construct(
        public TypeName $name,
        public Description $description,
        public TypeVersion $version,
    ) {}
}
