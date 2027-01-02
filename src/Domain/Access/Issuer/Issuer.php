<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Objects\Authorship;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Description;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Value\DateTimeValue;

/** Somebody whose tokens are believed, as far as this says. */
final readonly class Issuer
{
    /**
     * @param ClaimName|null $profileClaim null when there is one profile, and no token names it
     * @param DateTimeValue|null $issuedAfter every token issued by then has ended
     */
    public function __construct(
        public IssuerName $name,
        public Description $description,
        public IssuerIdentifier $identifier,
        public TokenAudience $audience,
        public IssuerKeys $keys,
        public IssuedProfiles $profiles,
        public ?ClaimName $profileClaim,
        public ValueSources $values,
        public ClaimName $actorClaim,
        public LongestLife $longestLife,
        public ?DateTimeValue $issuedAfter,
        public RevisionNumber $revision,
        public Authorship $changed,
    ) {
        if ($profileClaim === null && $profiles->only() === null) {
            throw new ValueNotValid('With several profiles, a claim says which one a token is for.');
        }
    }
}
