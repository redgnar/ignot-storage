<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Objects\Signature;
use App\Domain\Types\TypeName;

interface ProfileRepository
{
    public function find(ProfileName $name): ?Profile;

    /** In the order of their names, those with a rule for the type. One that cannot be understood opens nothing, and is left out. */
    public function withRuleFor(TypeName $type): Profiles;

    /** As find(), and until the end of the transaction nobody replaces or removes it. */
    public function hold(ProfileName $name): ?Profile;

    /** What save() would replace. Until the end of the transaction nobody else does. */
    public function replaced(ProfileName $name): ?ReplacedProfile;

    /** One whose name nobody has. When somebody was faster, the work of the transaction begins again. */
    public function add(Profile $profile, Signature $signature): void;

    /** Replaces the one of the same name. */
    public function save(Profile $profile, Signature $signature): void;

    /**
     * Removes it with every token that was issued for it.
     *
     * @return bool false when there is none
     */
    public function remove(ProfileName $name): bool;
}
