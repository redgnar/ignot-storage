<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Description;

/** Who reads with it sees what its rules name, and nothing else. */
final readonly class Profile
{
    public function __construct(
        public ProfileName $name,
        public Description $description,
        public ParameterNames $parameters,
        public TypeRules $types,
        public RevisionNumber $revision,
    ) {}

    /** Whether the values leave no parameter open, also one that was added after they were given. */
    public function isFilledBy(GivenValues $values): bool
    {
        return array_all(iterator_to_array($this->parameters), static fn(ParameterName $parameter): bool => $values->of($parameter) !== null);
    }
}
