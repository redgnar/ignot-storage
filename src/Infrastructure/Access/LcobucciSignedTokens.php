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
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

/** The only place that knows the library. */
final readonly class LcobucciSignedTokens implements SignedTokens
{
    /** Two numbers of 32 bytes. */
    private const int ES256_BYTES = 64;

    private const string CURVE = 'prime256v1';

    private const int RSA_BITS = 2048;

    private const int EXPONENT_BYTES = 32;

    /** Nobody's: no issuer has it, and nothing it says is believed. */
    private const string STAND_IN = <<<'PEM'
        -----BEGIN PUBLIC KEY-----
        MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE3rHDFU3EgZYPKKxeRatsaJsjoCuf
        qxFoGOciKKAhaaqQaih2PavNjxVjfFxhtttedN+b4MjHsCAgew5alqmHcw==
        -----END PUBLIC KEY-----
        PEM;

    public function canCheckWith(IssuerKey $key): bool
    {
        return self::isFit($key->algorithm, $key->publicKey->pem);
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
            self::isFit(KeyAlgorithm::Es256, self::STAND_IN);
            self::signer(KeyAlgorithm::Es256)->verify(str_repeat("\1", self::ES256_BYTES), '-', InMemory::plainText(self::STAND_IN));

            return null;
        }

        // Also a key that was registered before this was asked.
        if (!$this->canCheckWith($key)) {
            return null;
        }

        \assert($key->publicKey->pem !== '');
        $isSigned = new Validator()->validate($token, new SignedWith(self::signer($key->algorithm), InMemory::plainText($key->publicKey->pem)));

        return $isSigned ? new Claims($token->claims()->all()) : null;
    }

    /** The library looks at the length alone, and fails at other kinds of keys. */
    private static function isFit(KeyAlgorithm $algorithm, string $pem): bool
    {
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        return \is_array($details) && match ($algorithm) {
            KeyAlgorithm::Es256 => ($details['type'] ?? null) === \OPENSSL_KEYTYPE_EC && \is_array($details['ec'] ?? null) && ($details['ec']['curve_name'] ?? null) === self::CURVE,
            KeyAlgorithm::Rs256 => ($details['type'] ?? null) === \OPENSSL_KEYTYPE_RSA && $details['bits'] >= self::RSA_BITS && \is_array($details['rsa'] ?? null) && self::isFitForRsa($details['rsa']['n'] ?? null, $details['rsa']['e'] ?? null),
        };
    }

    /** With an exponent of 1 everybody can sign, and the other ones are no keys at all. */
    private static function isFitForRsa(mixed $modulus, mixed $exponent): bool
    {
        if (!\is_string($modulus) || !\is_string($exponent)) {
            return false;
        }

        $exponent = ltrim($exponent, "\0");

        return self::isOdd($modulus) && self::isOdd($exponent) && $exponent !== "\1" && \strlen($exponent) <= self::EXPONENT_BYTES;
    }

    private static function isOdd(string $number): bool
    {
        return $number !== '' && \ord($number[-1]) % 2 === 1;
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
