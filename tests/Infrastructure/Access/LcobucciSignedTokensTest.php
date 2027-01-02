<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Access;

use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\IssuerKey;
use App\Domain\Access\Issuer\KeyAlgorithm;
use App\Domain\Access\Issuer\KeyId;
use App\Domain\Access\Issuer\PublicKey;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Infrastructure\Access\LcobucciSignedTokens;
use App\Tests\TokenSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LcobucciSignedTokensTest extends TestCase
{
    /** Made for the tests. The last has parameters of its own, and the private key 1. */
    private const array KEYS = [
        'Ed25519' => "-----BEGIN PUBLIC KEY-----\nMCowBQYDK2VwAyEAhGu/o2AofHkBnwg9EszUQ3oYH/r2hmaOaS1/FJPtGoc=\n-----END PUBLIC KEY-----\n",
        'X25519' => "-----BEGIN PUBLIC KEY-----\nMCowBQYDK2VuAyEAwSGznwwiU1GEfXXWuGLne88dz5UM1cUZX2TPB2o4U0Y=\n-----END PUBLIC KEY-----\n",
        'RSA-PSS' => "-----BEGIN PUBLIC KEY-----\nMIIBIDALBgkqhkiG9w0BAQoDggEPADCCAQoCggEBAOeIOsnGsgDtLoJpOD7m+/fA\nHRtIsNkAusByWxoYdMMnhwUQXAETgDl087rbYdD/W7NexU+4FlHNNljZWAnmULqu\nuPalnSpVNCy4bH7a+wHzkcHf1ZV1lYq9VIU/0G78DI5/BZ190VPOkZyOOgiN6mPK\nyZj91mHDZ+qzJ47y6sePC3v6feHW7eXRQ9MXzKxUKpzYrxTCk1/9WbELXruO9YD0\nlAdfGNQR4YxbiL3TiP/wRY2hg61pSE/bNc/iASSIDXrurhX+eHbrz7rLk2ABOQLr\nAb4l0U0cezPqzt5QwY6LT+Pbwh/iu2I7HiqlhsiGFZKM5IOtYebq0d/SMaxNJRsC\nAwEAAQ==\n-----END PUBLIC KEY-----\n",
        'the point at infinity' => "-----BEGIN PUBLIC KEY-----\nMBkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDAgAA\n-----END PUBLIC KEY-----\n",
        'another generator' => "-----BEGIN PUBLIC KEY-----\nMIIBSzCCAQMGByqGSM49AgEwgfcCAQEwLAYHKoZIzj0BAQIhAP////8AAAABAAAA\nAAAAAAAAAAAA////////////////MFsEIP////8AAAABAAAAAAAAAAAAAAAA////\n///////////8BCBaxjXYqjqT57PrvVV2mIa8ZR0GsMxTsPY7zjw+J9JgSwMVAMSd\nNgiG5wSTamZ44ROdJreBn36QBEEEFPYB260pgGUsE/SldLp1iyIpTbfXvq9V4hx/\ndVT7AeFG/ydww6hMCtJNYhd2oYnsleyk2vQc5RA6wemoaeTYwAIhAP////8AAAAA\n//////////+85vqtpxeehPO5ysL8YyVRAgEBA0IABBT2AdutKYBlLBP0pXS6dYsi\nKU23176vVeIcf3VU+wHhRv8ncMOoTArSTWIXdqGJ7JXspNr0HOUQOsHpqGnk2MA=\n-----END PUBLIC KEY-----\n",
    ];

    public function testAKeyIsOnlyForItsAlgorithm(): void
    {
        // GIVEN
        $tokens = new LcobucciSignedTokens();
        $cases = [
            [true, KeyAlgorithm::Es256, TokenSigner::es256()->publicKey()],
            [true, KeyAlgorithm::Rs256, TokenSigner::rs256()->publicKey()],
            [false, KeyAlgorithm::Rs256, TokenSigner::es256()->publicKey()],
            [false, KeyAlgorithm::Es256, TokenSigner::rs256()->publicKey()],
            [false, KeyAlgorithm::Es256, TokenSigner::es256('secp384r1')->publicKey()],
            [false, KeyAlgorithm::Rs256, TokenSigner::rs256(1024)->publicKey()],
            [false, KeyAlgorithm::Es256, "-----BEGIN PUBLIC KEY-----\nTESTKEY=\n-----END PUBLIC KEY-----"],
        ];

        foreach ($cases as $number => [$accepted, $algorithm, $pem]) {
            // THEN
            self::assertSame($accepted, $tokens->canCheckWith(new IssuerKey(new KeyId('a'), $algorithm, new PublicKey($pem))), 'Case ' . $number);
        }
    }

    public function testOnlyTheKeyAndItsAlgorithmOpenAToken(): void
    {
        // GIVEN
        $tokens = new LcobucciSignedTokens();
        [$elliptic, $rsa] = [TokenSigner::es256(), TokenSigner::rs256()];
        [$first, $second] = [new IssuerKey(new KeyId('a'), KeyAlgorithm::Es256, new PublicKey($elliptic->publicKey())), new IssuerKey(new KeyId('b'), KeyAlgorithm::Rs256, new PublicKey($rsa->publicKey()))];
        $token = $elliptic->sign(['iss' => 'north']);
        $short = implode('.', \array_slice(explode('.', $token), 0, 2)) . '.YWJj';

        // THEN
        self::assertSame('north', $tokens->signedWith(new SignedTokenText($token), $first)?->of(new ClaimName('iss')));
        self::assertSame('north', $tokens->signedWith(new SignedTokenText($rsa->sign(['iss' => 'north'])), $second)?->of(new ClaimName('iss')));
        self::assertNull($tokens->signedWith(new SignedTokenText($token), null));
        self::assertNull($tokens->signedWith(new SignedTokenText($token), $second));
        self::assertNull($tokens->signedWith(new SignedTokenText($short), $first));
    }

    /** @param non-empty-string $pem */
    #[DataProvider('unfit')]
    public function testAKeyOfAnotherKindIsRefused(KeyAlgorithm $algorithm, string $pem): void
    {
        self::assertFalse(new LcobucciSignedTokens()->canCheckWith(new IssuerKey(new KeyId('a'), $algorithm, new PublicKey($pem))));
    }

    /** @return iterable<string, array{KeyAlgorithm, string}> */
    public static function unfit(): iterable
    {
        foreach (self::KEYS as $kind => $pem) {
            yield $kind . ', ES256' => [KeyAlgorithm::Es256, $pem];
            yield $kind . ', RS256' => [KeyAlgorithm::Rs256, $pem];
        }

        foreach (['secp256k1', 'brainpoolP256r1'] as $curve) {
            yield $curve => [KeyAlgorithm::Es256, TokenSigner::es256($curve)->publicKey()];
        }

        [$modulus, $exponent] = TokenSigner::rs256()->numbers();

        foreach (['0' => "\0", '1' => "\1", '2' => "\2", '4' => "\4", '65536' => "\1\0\0", 'of 33 bytes' => str_repeat("\1", 33), 'as large as the modulus' => $modulus] as $name => $number) {
            yield 'an exponent of ' . $name => [KeyAlgorithm::Rs256, TokenSigner::rsaKeyOf($modulus, $number)];
        }

        yield 'an even modulus' => [KeyAlgorithm::Rs256, TokenSigner::rsaKeyOf(substr($modulus, 0, -1) . "\2", $exponent)];
        yield 'a modulus that is too short' => [KeyAlgorithm::Rs256, TokenSigner::rsaKeyOf("\x7f" . substr($modulus, 1), $exponent)];
    }

    public function testUsualKeysAreTaken(): void
    {
        // GIVEN
        [$modulus, $exponent] = TokenSigner::rs256()->numbers();

        foreach ([$exponent, "\3", str_repeat("\1", 32)] as $number) {
            // THEN
            self::assertTrue(new LcobucciSignedTokens()->canCheckWith(new IssuerKey(new KeyId('a'), KeyAlgorithm::Rs256, new PublicKey(TokenSigner::rsaKeyOf($modulus, $number)))));
        }
    }

    public function testATokenThatEverybodyCanSignIsRefusedEvenWhenItsKeyIsRegistered(): void
    {
        // GIVEN
        [$modulus] = TokenSigner::rs256()->numbers();
        $signed = TokenSigner::unsigned(['iss' => 'north'], ['alg' => 'RS256', 'kid' => 'a']);
        $hash = (string) hex2bin('3031300d060960864801650304020105000420') . hash('sha256', $signed, true);
        $signature = "\0\1" . str_repeat("\xff", \strlen($modulus) - \strlen($hash) - 3) . "\0" . $hash;
        $pem = TokenSigner::rsaKeyOf($modulus, "\1");

        // WHEN
        $claims = new LcobucciSignedTokens()->signedWith(new SignedTokenText($signed . '.' . TokenSigner::encoded($signature)), new IssuerKey(new KeyId('a'), KeyAlgorithm::Rs256, new PublicKey($pem)));

        // THEN
        self::assertSame(1, openssl_verify($signed, $signature, $pem, \OPENSSL_ALGO_SHA256));
        self::assertNull($claims);
    }
}
