<?php

declare(strict_types=1);

namespace App\Domain\Access;

interface AccessTokenRepository
{
    public function add(AccessToken $token): void;

    /** Also one that has ended. */
    public function find(AccessTokenHash $hash): ?AccessToken;

    /** A token that is not there is not an error. */
    public function remove(AccessTokenHash $hash): void;

    /** @return int how many had ended by that moment, and are removed */
    public function removeEnded(\DateTimeImmutable $now): int;
}
