<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer\Document;

use App\Domain\Access\GivenValue;
use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\IssuedProfiles;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerKeys;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\LongestLife;
use App\Domain\Access\Issuer\TokenAudience;
use App\Domain\Access\Issuer\ValueSources;
use App\Domain\Access\ParameterName;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Description;
use App\Domain\Types\Value\DateTimeValue;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Name as Key;

/** An issuer as it was sent: its shape is right, and its rules are not checked yet. */
final readonly class IssuerDocument
{
    /**
     * The mapper does not follow the imports, hence the whole name of a class.
     *
     * @param list<\App\Domain\Access\Issuer\IssuerKey> $keys
     * @param list<\App\Domain\Access\ProfileName> $profiles
     * @param array<array-key, ValueSourceDocument> $values by the name of the parameter
     */
    public function __construct(
        public Description $description,
        public IssuerIdentifier $issuer,
        public TokenAudience $audience,
        #[Constraints(minItems: 1, maxItems: IssuerKeys::MAX)]
        public array $keys,
        #[Constraints(minItems: 1, maxItems: IssuedProfiles::MAX)]
        public array $profiles,
        #[Key('actor_claim')]
        public ClaimName $actorClaim,
        #[Key('profile_claim')]
        public ?ClaimName $profileClaim = null,
        public array $values = [],
        #[Key('longest_life')]
        public ?LongestLife $longestLife = null,
        #[Key('issued_after')]
        public ?DateTimeValue $issuedAfter = null,
    ) {}

    public static function of(Issuer $issuer): self
    {
        $values = [];

        foreach ($issuer->values as $source) {
            $values[$source->parameter->value] = $source->from instanceof GivenValue ? new ValueSourceDocument($source->from->value) : new ValueSourceDocument(claim: $source->from);
        }

        return new self($issuer->description, $issuer->identifier, $issuer->audience, [...$issuer->keys], [...$issuer->profiles], $issuer->actorClaim, $issuer->profileClaim, $values, $issuer->longestLife, $issuer->issuedAfter);
    }

    /** Refuses the first thing wrong. */
    public function named(IssuerName $name, RevisionNumber $revision, Authorship $changed): Issuer
    {
        $sources = [];

        foreach ($this->values as $parameter => $source) {
            $sources[] = $source->of(new ParameterName((string) $parameter));
        }

        return new Issuer($name, $this->description, $this->issuer, $this->audience, new IssuerKeys(...$this->keys), new IssuedProfiles(...$this->profiles), $this->profileClaim, new ValueSources(...$sources), $this->actorClaim, $this->longestLife ?? new LongestLife(), $this->issuedAfter, $revision, $changed);
    }
}
