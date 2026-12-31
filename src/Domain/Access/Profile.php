<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Description;

/** Who reads with it sees what its rules name, and nothing else. */
final readonly class Profile
{
    public function __construct(
        public ProfileName $name,
        public Description $description,
        public ParameterNames $parameters,
        public TypeRules $types,
    ) {}
}
