<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\ApplicationKey;
use App\Application\Access\ApplicationName;
use App\Application\Access\Port\TrustedCallers;
use App\Application\Access\TrustedCaller;

final readonly class CallersWithKey implements TrustedCallers
{
    /** @param array<array-key, string> $hashes the SHA-256 of the key of each application, by its name */
    public function __construct(private array $hashes) {}

    public function recognize(?ApplicationKey $key): ?TrustedCaller
    {
        if ($key === null) {
            return null;
        }

        $hash = hash('sha256', $key->value);
        $known = null;

        // All of them, so that the time does not say which one was close.
        foreach ($this->hashes as $name => $one) {
            $known = hash_equals($one, $hash) ? new TrustedCaller(new ApplicationName((string) $name)) : $known;
        }

        return $known;
    }
}
