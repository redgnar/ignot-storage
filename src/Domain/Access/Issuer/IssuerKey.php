<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use Ingot\Attribute\Name as Key;

final readonly class IssuerKey
{
    public function __construct(
        public KeyId $id,
        public KeyAlgorithm $algorithm,
        #[Key('public_key')]
        public PublicKey $publicKey,
    ) {}
}
