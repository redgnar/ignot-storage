<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\FindReader;
use App\Application\Access\Issuer\CheckClaims;
use App\Application\Access\Issuer\FindSignedAccess;
use App\Application\Access\Issuer\SignedAccess;
use App\Application\Access\RefusalReason;
use App\Application\Access\VisibleTypes;
use App\Application\Types\GetType;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\GivenValue;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Domain\Access\ProfileName;
use App\Domain\Types\TypeName;
use App\Infrastructure\Access\LcobucciSignedTokens;
use App\Tests\Application\Access\Fake\InMemoryAccess;
use App\Tests\Application\Access\Issuer\Fake\InMemoryIssuerReader;
use App\Tests\TokenSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** Each known mistake with signed tokens, and what keeps it out. The clock stands at 12:00. */
final class SignedTokensTest extends IssuersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->register();
    }

    public function testASignedTokenStandsForItsProfileAndValues(): void
    {
        // WHEN
        $access = $this->access($this->signer->sign($this->claims()));
        $reader = $this->finder()(new SignedTokenText($this->signer->sign($this->claims())), false);

        // THEN
        self::assertSame(['worker', 'north:u-17', null, 'north'], [$access->grant->profile->value, $access->grant->actor->value, $access->grant->only, $access->issuer->value]);
        self::assertSame(['unit' => self::UNIT, 'city' => 'north'], array_column(array_map(static fn(GivenValue $value): array => [$value->parameter->value, $value->value], [...$reader->values]), 1, 0));
        self::assertSame(['worker', 'north', null], [$reader->profile->value, $reader->issuer?->value, $reader->only]);
        self::assertNotNull($reader->ruleOf(new TypeName('contract')));
        self::assertNull($reader->ruleOf(new TypeName('unit')));
    }

    public function testBothAlgorithmsAreChecked(): void
    {
        // GIVEN
        $other = TokenSigner::rs256();
        $this->register(['keys' => [$this->signer->registered(), $other->registered('k2')]]);

        // THEN
        self::assertSame('worker', $this->access($other->sign($this->claims(), ['kid' => 'k2']))->profile->name->value);
        self::assertSame('worker', $this->access($this->signer->sign($this->claims()))->profile->name->value);
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $other->sign($this->claims()));
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $this->signer->sign($this->claims(), ['kid' => 'k2']));
    }

    public function testTheAlgorithmIsThatOfTheKey(): void
    {
        // GIVEN
        $valid = $this->signer->sign($this->claims());
        [, $claims, $signature] = explode('.', $valid);
        $renamed = static fn(mixed $algorithm): string => TokenSigner::unsigned('', ['alg' => $algorithm, 'kid' => 'k1']) . $claims . '.' . $signature;

        foreach (['none', 'None', 'HS256', 'ES384', 'RS256', 'PS256', '', null, ['ES256']] as $algorithm) {
            // THEN
            $this->assertRefusedFor(RefusalReason::SignatureWrong, $renamed($algorithm));
            $this->assertRefusedFor(RefusalReason::SignatureWrong, $this->signer->sign($this->claims(), ['alg' => $algorithm]));
        }
    }

    public function testAPublicKeyIsNoSecret(): void
    {
        foreach ([$this->signer, TokenSigner::rs256()] as $signer) {
            // GIVEN
            $this->register(['keys' => [$signer->registered()]]);

            foreach ([$signer->publicKey(), trim($signer->publicKey()), base64_encode($signer->publicKey())] as $secret) {
                // WHEN
                $signed = TokenSigner::unsigned($this->claims(), ['alg' => 'HS256', 'kid' => 'k1']);
                $forged = $signed . '.' . TokenSigner::encoded(hash_hmac('sha256', $signed, $secret, true));

                // THEN
                $this->assertRefusedFor(RefusalReason::SignatureWrong, $forged);
            }
        }
    }

    public function testAKeyInTheTokenIsNotRead(): void
    {
        // GIVEN
        $attacker = TokenSigner::es256();
        $brought = ['jwk' => ['kty' => 'EC', 'pem' => $attacker->publicKey()], 'jku' => 'https://attacker.example/keys', 'x5u' => 'https://attacker.example/key', 'x5c' => [$attacker->publicKey()]];

        // THEN
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $attacker->sign($this->claims(), $brought));

        foreach ([$attacker->publicKey(), 'https://attacker.example/keys', 'file:///etc/passwd', '../k1', 'K1'] as $id) {
            $this->assertRefusedFor(RefusalReason::KeyUnknown, $attacker->sign($this->claims(), ['kid' => strtr($id, ["\n" => '', ' ' => ''])] + $brought));
        }

        // Only what the token brings is ignored, not the token.
        self::assertSame('worker', $this->access($this->signer->sign($this->claims(), $brought))->profile->name->value);
    }

    public function testNobodySignsForAnotherIssuer(): void
    {
        // GIVEN
        $south = TokenSigner::es256();
        $this->register(['issuer' => 'https://login.south.example', 'keys' => [$south->registered('k2')]], 'south');

        // THEN
        $this->assertRefusedFor(RefusalReason::KeyUnknown, $south->sign($this->claims(), ['kid' => 'k2']), 'north');
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $south->sign($this->claims()), 'north');
        $this->assertRefusedFor(RefusalReason::IssuerUnknown, $south->sign($this->claims(['iss' => 'https://login.south.example/']), ['kid' => 'k2']), null);
        self::assertSame('south:u-17', $this->access($south->sign($this->claims(['iss' => 'https://login.south.example']), ['kid' => 'k2']))->grant->actor->value);
    }

    public function testATokenThatDoesNotSayWhoSignedItIsRefused(): void
    {
        foreach ([null, 7, ['https://login.north.example'], '', "https://login.north.example\n"] as $issuer) {
            $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign($this->claims(['iss' => $issuer])));
        }

        foreach ([null, 7, ['k1'], ''] as $key) {
            $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign($this->claims(), ['kid' => $key]));
        }

        $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign($this->claims(), ['crit' => ['exp']]));
        $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign('[1'));
        $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign('"a"'));
        $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, 'e30.e30.A');
    }

    #[DataProvider('audiences')]
    public function testATokenIsForThisStore(bool $accepted, mixed $audience): void
    {
        // GIVEN
        $token = $this->signer->sign($this->claims(['aud' => $audience]));

        // THEN
        $accepted ? self::assertSame('worker', $this->access($token)->profile->name->value) : $this->assertRefusedFor(RefusalReason::AnotherAudience, $token);
    }

    /** @return iterable<string, array{bool, mixed}> */
    public static function audiences(): iterable
    {
        yield 'ours' => [true, 'store'];
        yield 'ours among others' => [true, ['app', 'store']];
        yield 'another' => [false, 'app'];
        yield 'others' => [false, ['app', 'stores']];
        yield 'another case' => [false, 'Store'];
        yield 'the beginning' => [false, 'store/'];
        yield 'nobody' => [false, []];
    }

    public function testATokenForNobodyOrWithAStrangeAudienceIsRefused(): void
    {
        $this->assertRefusedFor(RefusalReason::AnotherAudience, $this->signer->sign(array_diff_key($this->claims(), ['aud' => 1])));

        foreach ([true, 0, [['store']], ['a' => 'store']] as $audience) {
            $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign($this->claims(['aud' => $audience])));
        }
    }

    /** @param array<string, int|float> $times in seconds from now */
    #[DataProvider('times')]
    public function testATokenHasAShortLifeThatIsNow(?RefusalReason $reason, array $times): void
    {
        // GIVEN
        $now = $this->clock->now()->getTimestamp();
        $token = $this->signer->sign(array_map(static fn(int|float $seconds): int|float => $now + $seconds, $times) + array_diff_key($this->claims(), ['iat' => 1, 'exp' => 1]));

        // THEN
        $reason === null ? self::assertSame('worker', $this->access($token)->profile->name->value) : $this->assertRefusedFor($reason, $token);
    }

    /** @return iterable<string, array{RefusalReason|null, array<string, int|float>}> */
    public static function times(): iterable
    {
        yield 'the longest life' => [null, ['iat' => 0, 'exp' => 900]];
        yield 'a second longer' => [RefusalReason::LifeTooLong, ['iat' => 0, 'exp' => 901]];
        yield 'a part of a second longer' => [RefusalReason::LifeTooLong, ['iat' => 0, 'exp' => 900.5]];
        yield 'ten years' => [RefusalReason::LifeTooLong, ['iat' => 0, 'exp' => 315_360_000]];
        yield 'ten years, from the future' => [RefusalReason::NotYetValid, ['iat' => 315_360_000, 'exp' => 315_360_900]];
        yield 'no end' => [RefusalReason::TimeMissing, ['iat' => 0]];
        yield 'no beginning' => [RefusalReason::TimeMissing, ['exp' => 900]];
        yield 'neither' => [RefusalReason::TimeMissing, []];
        yield 'issued by a clock that is ahead' => [null, ['iat' => 30, 'exp' => 900]];
        yield 'too far ahead' => [RefusalReason::NotYetValid, ['iat' => 31, 'exp' => 900]];
        yield 'ended by a clock that is behind' => [null, ['iat' => -900, 'exp' => -29]];
        yield 'too long ago' => [RefusalReason::TokenEnded, ['iat' => -900, 'exp' => -30]];
        yield 'from now on' => [null, ['iat' => 0, 'nbf' => 30, 'exp' => 900]];
        yield 'from later on' => [RefusalReason::NotYetValid, ['iat' => 0, 'nbf' => 31, 'exp' => 900]];
    }

    public function testATimeThatIsNoneIsRefused(): void
    {
        foreach (['exp', 'iat', 'nbf'] as $claim) {
            foreach ([null, 'never', [1], true, 1e300] as $time) {
                $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign($this->claims([$claim => $time])));
            }
        }

        $this->assertRefusedFor(RefusalReason::SignedTokenUnreadable, $this->signer->sign('{"iss": "https://login.north.example", "exp": 1e999}'));
    }

    public function testTheLongestLifeIsThatOfTheRegistration(): void
    {
        // GIVEN
        $token = $this->signer->sign($this->claims());

        // WHEN
        $this->register(['longest_life' => 899]);

        // THEN
        $this->assertRefusedFor(RefusalReason::LifeTooLong, $token);
    }

    public function testEveryOlderTokenEndsAtOnce(): void
    {
        // GIVEN
        $now = $this->clock->now()->getTimestamp();
        $old = $this->signer->sign($this->claims(['iat' => $now]));

        // WHEN
        $this->register(['issued_after' => '2026-12-31T12:00:00Z']);

        // THEN
        $this->assertRefusedFor(RefusalReason::IssuedTooEarly, $old);
        self::assertSame('worker', $this->access($this->signer->sign($this->claims(['iat' => $now + 1])))->profile->name->value);
    }

    public function testAnIssuerGivesOnlyItsProfiles(): void
    {
        // GIVEN
        $this->register(['profiles' => ['worker', 'auditor'], 'profile_claim' => 'https://store.example/profile']);
        $this->save('owner', '{"description": "C.", "types": {"contract": {"classifications": {"public": "show"}}}}');
        $named = fn(mixed $profile): string => $this->signer->sign($this->claims(['https://store.example/profile' => $profile]));

        // THEN
        self::assertSame(['auditor', 'worker'], [$this->access($named('auditor'))->profile->name->value, $this->access($named('worker'))->profile->name->value]);

        foreach (['owner', 'nobody', 'Worker', "worker\n", '', null, ['worker'], ['worker', 'owner'], 0, true] as $profile) {
            $this->assertRefusedFor(RefusalReason::ProfileNotGiven, $named($profile));
        }

        $this->assertRefusedFor(RefusalReason::ProfileNotGiven, $this->signer->sign($this->claims()));
    }

    public function testWithOneProfileATokenCanLeaveItOutButNotNameAnother(): void
    {
        // GIVEN
        $this->register(['profile_claim' => 'p']);

        // THEN
        self::assertSame(['worker', 'worker'], [$this->access($this->signer->sign($this->claims()))->profile->name->value, $this->access($this->signer->sign($this->claims(['p' => 'worker'])))->profile->name->value]);
        $this->assertRefusedFor(RefusalReason::ProfileNotGiven, $this->signer->sign($this->claims(['p' => 'auditor'])));
        $this->assertRefusedFor(RefusalReason::ProfileNotGiven, $this->signer->sign($this->claims(['p' => null])));
    }

    public function testAClaimForAFixedValueIsIgnored(): void
    {
        // WHEN
        $access = $this->access($this->signer->sign($this->claims(['city' => 'south', 'values' => ['city' => 'south'], 'fixed' => 'south'])));

        // THEN
        self::assertSame(['unit' => self::UNIT, 'city' => 'north'], array_column(array_map(static fn(GivenValue $value): array => [$value->parameter->value, $value->value], [...$access->grant->values]), 1, 0));
    }

    #[TestWith([RefusalReason::ValueMissing, 'unit_id', null])]
    #[TestWith([RefusalReason::ClaimOfAnotherKind, 'unit_id', [self::UNIT]])]
    #[TestWith([RefusalReason::ClaimOfAnotherKind, 'unit_id', ['a' => 1]])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', null])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', ''])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', 17])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', true])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', ['u-17']])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', "u-17\nAccess granted"])]
    #[TestWith([RefusalReason::ActorUnfit, 'sub', "u-17\n"])]
    public function testAClaimOfAnotherKindIsRefused(RefusalReason $reason, string $claim, mixed $value): void
    {
        $this->assertRefusedFor($reason, $this->signer->sign($this->claims([$claim => $value])));
        // Of a claim that is not there it is the same as of null.
        if ($value === null) {
            $this->assertRefusedFor($reason, $this->signer->sign(array_diff_key($this->claims(), [$claim => 1])));
        }
    }

    public function testWhoReadsHasTheLengthThatIsKept(): void
    {
        self::assertSame(200, \strlen($this->access($this->signer->sign($this->claims(['sub' => str_repeat('a', 194)])))->grant->actor->value));
        $this->assertRefusedFor(RefusalReason::ActorUnfit, $this->signer->sign($this->claims(['sub' => str_repeat('a', 195)])));
    }

    public function testAValueThatDoesNotFitItsFieldOpensNothing(): void
    {
        // GIVEN
        $reader = $this->finder()(new SignedTokenText($this->signer->sign($this->claims(['unit_id' => 'north']))), false);
        $visible = new VisibleTypes(new GetType($this->types));

        // THEN
        try {
            $visible->find($reader, new TypeName('contract'));
            self::fail('It was opened.');
        } catch (AccessTokenRefused $refusal) {
            self::assertSame([RefusalReason::ValueUnfit, 'north'], [$refusal->reason, $refusal->issuer?->value]);
        }
    }

    public function testAnythingChangedInATokenIsNoticed(): void
    {
        // GIVEN
        [$header, , $signature] = explode('.', $this->signer->sign($this->claims()));

        // THEN
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $header . '.' . explode('.', $this->signer->sign($this->claims(['sub' => 'u-18'])))[1] . '.' . $signature);
        $this->assertRefusedFor(RefusalReason::SignatureWrong, $header . '.' . explode('.', $this->signer->sign($this->claims()))[1] . '.' . TokenSigner::encoded(str_repeat("\0", 64)));
        $this->assertRefusedFor(RefusalReason::SignatureWrong, TokenSigner::es256()->sign($this->claims()));
    }

    public function testNothingIsBelievedBeforeTheSignature(): void
    {
        // GIVEN
        $attacker = TokenSigner::es256();

        // THEN
        foreach ([['aud' => 'app'], ['exp' => 1], ['sub' => null], ['unit_id' => []]] as $wrong) {
            $this->assertRefusedFor(RefusalReason::SignatureWrong, $attacker->sign($this->claims($wrong)));
        }
    }

    public function testWhatIsChangedCountsWithTheNextRequest(): void
    {
        // GIVEN
        $token = $this->signer->sign($this->claims());
        $this->access($token);

        // THEN
        $this->save('worker', '{"description": "A.", "parameters": ["unit", "number"], "types": {"contract": {"filter": "unit == given.unit and number == given.number"}}}');
        $this->assertRefusedFor(RefusalReason::ValueMissing, $token);
        $this->profiles->remove(new ProfileName('worker'));
        $this->assertRefusedFor(RefusalReason::ProfileGone, $token);
        $this->register(['profiles' => ['auditor'], 'values' => new \stdClass()]);
        self::assertSame('auditor', $this->access($token)->profile->name->value);
        $this->register(['profiles' => ['auditor'], 'values' => new \stdClass(), 'keys' => [TokenSigner::es256()->registered('k2')]]);
        $this->assertRefusedFor(RefusalReason::KeyUnknown, $token);
        $this->issuers->remove(new IssuerName('north'));
        $this->assertRefusedFor(RefusalReason::IssuerUnknown, $token, null);
    }

    public function testASignedTokenIsNotTakenFromAnAddress(): void
    {
        // THEN
        $this->expectExceptionObject(new AccessTokenRefused(RefusalReason::TokenInAddress));

        // WHEN
        $this->finder()(new SignedTokenText($this->signer->sign($this->claims())), true);
    }

    public function testEachKindIsOnlyTriedAsWhatItIs(): void
    {
        self::assertFalse(SignedTokenText::isMeant(AccessTokenText::random()->value));
        self::assertTrue(SignedTokenText::isMeant($this->signer->sign($this->claims())));
    }

    private function access(string $token): SignedAccess
    {
        return $this->signedAccess()(new SignedTokenText($token));
    }

    private function signedAccess(): FindSignedAccess
    {
        return new FindSignedAccess(new LcobucciSignedTokens(), new InMemoryIssuerReader($this->issuers, $this->profiles), new CheckClaims($this->clock));
    }

    private function finder(): FindReader
    {
        return new FindReader(new InMemoryAccess($this->tokens, $this->profiles), $this->signedAccess(), $this->clock);
    }

    private function assertRefusedFor(RefusalReason $reason, string $token, ?string $issuer = 'north'): void
    {
        try {
            $this->access($token);
            self::fail('It was accepted.');
        } catch (AccessTokenRefused $refusal) {
            self::assertSame([$reason, 'Reading needs a valid access token.'], [$refusal->reason, $refusal->getMessage()]);
            self::assertSame($reason === RefusalReason::SignedTokenUnreadable ? null : $issuer, $refusal->issuer?->value);
        }
    }

    /**
     * @param array<array-key, mixed> $claims
     *
     * @return array<array-key, mixed>
     */
    private function claims(array $claims = []): array
    {
        $now = $this->clock->now()->getTimestamp();

        return $claims + ['iss' => 'https://login.north.example', 'aud' => 'store', 'iat' => $now, 'exp' => $now + 900, 'sub' => 'u-17', 'unit_id' => self::UNIT];
    }
}
