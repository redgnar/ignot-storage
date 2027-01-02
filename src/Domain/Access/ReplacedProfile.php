<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Objects\RevisionNumber;

/** What a profile that is saved takes the place of. */
final readonly class ReplacedProfile
{
    /** @param Profile|null $profile null when it cannot be understood any more */
    public function __construct(public RevisionNumber $revision, public ?Profile $profile) {}

    /** Also of the same versions of its types: saved for another one, it opens something else. */
    public function saysTheSameAs(Profile $new): bool
    {
        $former = $this->profile;

        return $former !== null
            && ProfileDocument::of($former)->saysTheSameAs(ProfileDocument::of($new))
            && array_all(iterator_to_array($new->types), static fn(TypeRule $rule): bool => $former->types->of($rule->type)?->checked->value === $rule->checked->value);
    }
}
