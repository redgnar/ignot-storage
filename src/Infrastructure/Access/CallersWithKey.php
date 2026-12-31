<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Application\Access\Port\TrustedCallers;

final readonly class CallersWithKey implements TrustedCallers
{
    /** @param array<string, string> $hashes the SHA-256 of the key of each application */
    public function __construct(private array $hashes) {}

    public function trust(?ApplicationKey $key): bool
    {
        if ($key === null) {
            return false;
        }

        $hash = hash('sha256', $key->value);
        $known = false;

        // All of them, so that the time does not say which one was close.
        foreach ($this->hashes as $one) {
            $known = hash_equals($one, $hash) || $known;
        }

        return $known;
    }
}
