<?php

declare(strict_types=1);

namespace App\Application\Types;

use App\Domain\Types\Version;

final readonly class TypeSummary
{
    public function __construct(
        public string $name,
        public string $description,
        public Version $version,
    ) {}
}
