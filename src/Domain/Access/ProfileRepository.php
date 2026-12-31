<?php

declare(strict_types=1);

namespace App\Domain\Access;

interface ProfileRepository
{
    public function find(ProfileName $name): ?Profile;

    /** As find(), and until the end of the transaction nobody replaces or removes it. */
    public function hold(ProfileName $name): ?Profile;

    /** Replaces the one of the same name. */
    public function save(Profile $profile): void;

    /**
     * Removes it with every token that was issued for it.
     *
     * @return bool false when there is none
     */
    public function remove(ProfileName $name): bool;
}
