<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Types\Exception\ValueNotValid;

final readonly class AccessToken
{
    public function __construct(
        public AccessTokenHash $hash,
        public AccessGrant $grant,
        public \DateTimeImmutable $endsAt,
    ) {}

    /** @param TokenLifetime|null $lifetime null for the usual one */
    public static function issue(AccessTokenHash $hash, AccessGrant $grant, ?TokenLifetime $lifetime, \DateTimeImmutable $now): self
    {
        $lifetime ??= new TokenLifetime($grant->only === null ? TokenLifetime::USUAL : FileScope::USUAL_LIFETIME);

        if ($grant->only?->allows($lifetime) === false) {
            throw new ValueNotValid(\sprintf('A token for one file is valid for at most %d seconds.', FileScope::MAX_LIFETIME));
        }

        // To the second, as it is kept.
        return new self($hash, $grant, $now->setTimestamp($now->getTimestamp() + $lifetime->seconds));
    }

    public function isValidAt(\DateTimeImmutable $moment): bool
    {
        return $moment < $this->endsAt;
    }
}
