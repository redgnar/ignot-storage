<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** In PEM. Nothing but a public key has this form, so a private one is never taken. */
#[Transparent]
final readonly class PublicKey
{
    public const int MAX_LENGTH = 2000;
    private const string PATTERN = '^-----BEGIN PUBLIC KEY-----\s[A-Za-z0-9+/=\s]+-----END PUBLIC KEY-----\s*$';

    public function __construct(
        #[\SensitiveParameter]
        #[Constraints(maxLength: self::MAX_LENGTH, pattern: self::PATTERN)]
        public string $pem,
    ) {
        if (preg_match('~' . self::PATTERN . '~D', $pem) !== 1 || \strlen($pem) > self::MAX_LENGTH) {
            throw new ValueNotValid(\sprintf('A public key is written in PEM, between "-----BEGIN PUBLIC KEY-----" and "-----END PUBLIC KEY-----", with at most %d characters.', self::MAX_LENGTH));
        }
    }
}
