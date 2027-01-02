<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Application\Access\Issuer\NamedKey;
use App\Application\Access\Issuer\Port\SignedTokens;
use App\Domain\Access\Issuer\Claims;
use App\Domain\Access\Issuer\IssuerIdentifier;
use App\Domain\Access\Issuer\IssuerKey;
use App\Domain\Access\Issuer\KeyAlgorithm;
use App\Domain\Access\Issuer\KeyId;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Domain\Types\Exception\ValueNotValid;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as RefusedByLibrary;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

/** The only place that knows the library. */
final readonly class LcobucciSignedTokens implements SignedTokens
{
    /** Two numbers of 32 bytes, so that the key is looked at too. */
    private const int ES256_BYTES = 64;

    /** Nobody's: no issuer has it, and nothing it says is believed. */
    private const string STAND_IN = <<<'PEM'
        -----BEGIN PUBLIC KEY-----
        MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE3rHDFU3EgZYPKKxeRatsaJsjoCuf
        qxFoGOciKKAhaaqQaih2PavNjxVjfFxhtttedN+b4MjHsCAgew5alqmHcw==
        -----END PUBLIC KEY-----
        PEM;

    public function canCheckWith(IssuerKey $key): bool
    {
        \assert($key->publicKey->pem !== '');

        try {
            self::tryOut($key->algorithm, $key->publicKey->pem);
        } catch (InvalidKeyProvided) {
            return false;
        }

        return true;
    }

    public function named(SignedTokenText $text): ?NamedKey
    {
        $token = self::parsed($text);
        [$issuer, $key] = [$token?->claims()->get('iss'), $token?->headers()->get('kid')];

        try {
            return \is_string($issuer) && \is_string($key) ? new NamedKey(new IssuerIdentifier($issuer), new KeyId($key)) : null;
        } catch (ValueNotValid) {
            return null;
        }
    }

    public function signedWith(SignedTokenText $text, ?IssuerKey $key): ?Claims
    {
        $token = self::parsed($text);

        if ($token === null) {
            return null;
        }

        // Where the library would not even look at the key, the time it took would say which keys there are.
        if ($key === null || $token->headers()->get('alg') !== $key->algorithm->value || ($key->algorithm === KeyAlgorithm::Es256 && \strlen($token->signature()->hash()) !== self::ES256_BYTES)) {
            self::tryOut(KeyAlgorithm::Es256, self::STAND_IN);

            return null;
        }

        \assert($key->publicKey->pem !== '');
        $isSigned = new Validator()->validate($token, new SignedWith(self::signer($key->algorithm), InMemory::plainText($key->publicKey->pem)));

        return $isSigned ? new Claims($token->claims()->all()) : null;
    }

    /**
     * @param non-empty-string $pem
     *
     * @throws InvalidKeyProvided
     */
    private static function tryOut(KeyAlgorithm $algorithm, string $pem): void
    {
        self::signer($algorithm)->verify(str_repeat("\1", self::ES256_BYTES), '-', InMemory::plainText($pem));
    }

    private static function parsed(SignedTokenText $text): ?UnencryptedToken
    {
        \assert($text->value !== '');

        try {
            $token = new Parser(new JoseEncoder())->parse($text->value);
        } catch (RefusedByLibrary) {
            return null;
        }

        return $token instanceof UnencryptedToken ? $token : null;
    }

    private static function signer(KeyAlgorithm $algorithm): Signer
    {
        return match ($algorithm) {
            KeyAlgorithm::Es256 => new Ecdsa\Sha256(),
            KeyAlgorithm::Rs256 => new Rsa\Sha256(),
        };
    }
}
