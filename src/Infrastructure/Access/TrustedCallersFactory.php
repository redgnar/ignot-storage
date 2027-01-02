<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\Port\TrustedCallers;

final class TrustedCallersFactory
{
    /**
     * @param string $callers "network" or "key"
     * @param string $keys for "key": name:hash,name:hash, with the SHA-256 of each key
     */
    public static function create(string $callers, #[\SensitiveParameter] string $keys): TrustedCallers
    {
        return match (true) {
            $callers === 'key' => new CallersWithKey(self::hashes($keys)),
            $callers === 'network' && $keys === '' => new NetworkCallers(),
            $callers === 'network' => throw new \InvalidArgumentException('APPLICATION_KEYS are read only when TRUSTED_CALLERS is "key", and it is "network".'),
            default => throw new \InvalidArgumentException('TRUSTED_CALLERS says who may use the management door: "network" or "key".'),
        };
    }

    /** @return array<array-key, string> */
    private static function hashes(#[\SensitiveParameter] string $keys): array
    {
        $hashes = [];

        foreach (explode(',', $keys) as $number => $entry) {
            if (preg_match('/^([A-Za-z0-9_-]+):([0-9a-f]{64})$/D', $entry, $parts) !== 1 || isset($hashes[$parts[1]])) {
                throw new \InvalidArgumentException(\sprintf('Entry %d of APPLICATION_KEYS is not the name of an application, a colon and the SHA-256 of its key, or the name is taken.', $number + 1));
            }

            if ($parts[2] === hash('sha256', '')) {
                throw new \InvalidArgumentException(\sprintf('The key of "%s" in APPLICATION_KEYS is empty.', $parts[1]));
            }

            $hashes[$parts[1]] = $parts[2];
        }

        return $hashes;
    }
}
