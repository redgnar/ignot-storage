<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Fake;

use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\AccessTokenRepository;
use App\Domain\Access\ProfileName;

final class InMemoryTokens implements AccessTokenRepository
{
    /** @var array<string, AccessToken> */
    private array $tokens = [];

    public function add(AccessToken $token): void
    {
        $this->tokens[$token->hash->value] = $token;
    }

    public function find(AccessTokenHash $hash): ?AccessToken
    {
        return $this->tokens[$hash->value] ?? null;
    }

    public function remove(AccessTokenHash $hash): void
    {
        unset($this->tokens[$hash->value]);
    }

    public function removeEnded(\DateTimeImmutable $now): int
    {
        return $this->keep(static fn(AccessToken $token): bool => $token->endsAt > $now);
    }

    public function removeOf(ProfileName $profile): void
    {
        $this->keep(static fn(AccessToken $token): bool => $token->grant->profile->value !== $profile->value);
    }

    /** @param callable(AccessToken): bool $stays */
    private function keep(callable $stays): int
    {
        $before = \count($this->tokens);
        $this->tokens = array_filter($this->tokens, $stays);

        return $before - \count($this->tokens);
    }
}
