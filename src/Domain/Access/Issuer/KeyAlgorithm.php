<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

/** Only those with a public key: with a shared secret, whoever can check a token can make one. */
enum KeyAlgorithm: string
{
    case Es256 = 'ES256';
    case Rs256 = 'RS256';
}
