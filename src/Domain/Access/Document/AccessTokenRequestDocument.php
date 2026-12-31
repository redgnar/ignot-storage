<?php

declare(strict_types=1);

namespace App\Domain\Access\Document;

use App\Domain\Access\AccessGrant;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValue;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TokenLifetime;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Name as Key;

/** What was asked for: its shape is right, and nothing is checked against the profile yet. */
final readonly class AccessTokenRequestDocument
{
    /** @param array<array-key, mixed> $values by the name of the parameter */
    public function __construct(
        public ProfileName $profile,
        public CallerIdentity $actor,
        public array $values = [],
        #[Key('valid_for')]
        public ?TokenLifetime $validFor = null,
        public ?FileScope $only = null,
    ) {}

    /** Refuses the first thing wrong. */
    public function grant(): AccessGrant
    {
        $values = [];

        foreach ($this->values as $parameter => $value) {
            if (!\is_scalar($value)) {
                throw new ValueNotValid(\sprintf('The parameter "%s" is given something that is not one value.', $parameter));
            }

            $values[] = new GivenValue(new ParameterName((string) $parameter), $value);
        }

        return new AccessGrant($this->profile, new GivenValues(...$values), $this->actor, $this->only);
    }
}
