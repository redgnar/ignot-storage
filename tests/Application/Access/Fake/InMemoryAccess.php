<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Fake;

use App\Application\Access\OpenedAccess;
use App\Application\Access\Port\AccessReader;
use App\Domain\Access\AccessTokenHash;

final readonly class InMemoryAccess implements AccessReader
{
    public function __construct(private InMemoryTokens $tokens, private InMemoryProfiles $profiles) {}

    public function find(AccessTokenHash $hash): ?OpenedAccess
    {
        $token = $this->tokens->find($hash);
        $profile = $token === null ? null : $this->profiles->find($token->grant->profile);

        return $token === null || $profile === null ? null : new OpenedAccess($token, $profile);
    }
}
