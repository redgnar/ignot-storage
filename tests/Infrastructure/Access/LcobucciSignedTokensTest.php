<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Access;

use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Domain\Access\Issuer\IssuerKey;
use App\Domain\Access\Issuer\KeyAlgorithm;
use App\Domain\Access\Issuer\KeyId;
use App\Domain\Access\Issuer\PublicKey;
use App\Infrastructure\Access\LcobucciSignedTokens;
use App\Tests\TokenSigner;
use PHPUnit\Framework\TestCase;

final class LcobucciSignedTokensTest extends TestCase
{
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
}
