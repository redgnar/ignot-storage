<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** Why a restoring does not undo what a deletion did to an object. */
enum LeftReason: string
{
    case NotAsked = 'restore.not_asked';
    case ReferenceNotAsked = 'restore.reference_not_asked';
    case Erased = 'restore.erased';
    case ChangedSince = 'restore.changed_since';
    case NothingKept = 'restore.nothing_kept';
    case WithoutOwner = 'restore.without_owner';
    case TargetNotBack = 'restore.target_not_back';
    case NotKnown = 'restore.not_known';

    public function message(): string
    {
        return match ($this) {
            self::NotAsked => 'They were deleted with it, and "with=deleted" brings them back.',
            self::ReferenceNotAsked => 'They lost a reference, and "with=deleted" sets it again.',
            self::Erased => 'They were erased since.',
            self::ChangedSince => 'They were changed or migrated, or deleted again, since.',
            self::NothingKept => 'Their former content is not kept, because their type was not versioned.',
            self::WithoutOwner => 'What they depend on did not come back.',
            self::TargetNotBack => 'They lost a reference to something that did not come back.',
            self::NotKnown => 'It was deleted before the store kept what goes with a deletion. What else was deleted or lost a reference is not known.',
        };
    }
}
