<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access\Issuer;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Issuer\ClaimName;
use App\Domain\Access\Issuer\Claims;
use App\Domain\Access\Issuer\Document\ValueSourceDocument;
use App\Domain\Access\Issuer\Exception\IssuerNotValid;
use App\Domain\Access\Issuer\IssuedProfiles;
use App\Domain\Access\Issuer\Issuer;
use App\Domain\Access\Issuer\IssuerKey;
use App\Domain\Access\Issuer\IssuerKeys;
use App\Domain\Access\Issuer\IssuerName;
use App\Domain\Access\Issuer\IssuerRules;
use App\Domain\Access\Issuer\KeyAlgorithm;
use App\Domain\Access\Issuer\KeyId;
use App\Domain\Access\Issuer\LongestLife;
use App\Domain\Access\Issuer\PublicKey;
use App\Domain\Access\Issuer\ReplacedIssuer;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Domain\Access\Issuer\ValueSource;
use App\Domain\Access\Issuer\ValueSources;
use App\Domain\Access\ParameterName;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\NameNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IssuerTest extends TestCase
{
    private const string KEY = "-----BEGIN PUBLIC KEY-----\nTESTKEY+/=\n-----END PUBLIC KEY-----\n";

    public function testAnIssuerIsWrittenAsItWasSent(): void
    {
        // GIVEN
        $sent = json_encode([
            'description' => 'Signs its own.',
            'issuer' => 'https://login.north.example',
            'audience' => 'https://store.example.org',
            'keys' => [['id' => 'a', 'algorithm' => 'ES256', 'public_key' => self::KEY], ['id' => 'b', 'algorithm' => 'RS256', 'public_key' => self::KEY]],
            'profiles' => ['partner', 'auditor'],
            'actor_claim' => 'sub',
            'profile_claim' => 'https://north.example/profile',
            'values' => ['unit' => ['claim' => 'unit_id'], 'level' => ['fixed' => 1.0], 'open' => ['fixed' => false], 'city' => ['fixed' => 'a']],
            'longest_life' => 60,
            'issued_after' => '2026-12-31T12:00:00Z',
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);

        // WHEN
        $issuer = self::issuer($sent);

        // THEN
        self::assertSame($sent, new AccessDocuments()->writeIssuer($issuer));
        self::assertSame(['north', 3, 'anna'], [$issuer->name->value, $issuer->revision->value, $issuer->changed->by->value]);
    }

    public function testADescriptionIsWrittenInItsOwnLetters(): void
    {
        self::assertStringContainsString('"Żuraw"', new AccessDocuments()->writeIssuer(self::issuer(self::document(['description' => 'Żuraw', 'longest_life' => 1]))));
        self::assertSame('The issuer is not valid: 0 finding(s).', new IssuerNotValid(ErrorReport::none())->getMessage());
    }

    public function testWhatAnIssuerHasIsAListWhateverItWasMadeOf(): void
    {
        // GIVEN
        $source = new ValueSource(new ParameterName('unit'), new ClaimName('unit_id'));
        $key = new IssuerKey(new KeyId('a'), KeyAlgorithm::Es256, new PublicKey("-----BEGIN PUBLIC KEY-----\nTESTKEY=\n-----END PUBLIC KEY-----"));

        foreach ([new IssuedProfiles(a: new ProfileName('reader')), new IssuerKeys(a: $key), new ValueSources(a: $source)] as $list) {
            // THEN
            self::assertSame([0], array_keys(iterator_to_array($list)));
        }
    }

    public function testWhatIsLeftOutIsTheUsual(): void
    {
        // WHEN
        $issuer = self::issuer(self::document());

        // THEN
        self::assertSame([900, null, null, []], [$issuer->longestLife->seconds, $issuer->issuedAfter, $issuer->profileClaim, iterator_to_array($issuer->values)]);
    }

    /** @param list<string> $expected */
    #[DataProvider('refused')]
    public function testEveryFindingIsAtItsPointer(array $expected, string $document): void
    {
        // WHEN
        try {
            $findings = IssuerRules::check(new AccessDocuments()->issuer($document));
        } catch (IssuerNotValid $refusal) {
            $findings = $refusal->findings;
        }

        // THEN
        self::assertSame($expected, self::said($findings));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        $key = static fn(string $id, string $algorithm = 'ES256', string $pem = self::KEY): array => ['id' => $id, 'algorithm' => $algorithm, 'public_key' => $pem];

        yield 'nothing' => [[], self::document()];
        yield 'five keys' => [[], self::document(['keys' => array_map($key, ['a', 'b', 'c', 'd', 'e'])])];
        yield 'six keys' => [['/keys schema.maxItems'], self::document(['keys' => array_map($key, ['a', 'b', 'c', 'd', 'e', 'f'])])];
        yield 'no key' => [['/keys schema.minItems'], self::document(['keys' => []])];
        yield 'the same id twice' => [['/keys/2/id issuer.repeated'], self::document(['keys' => [$key('a'), $key('b'), $key('a')]])];
        yield 'no algorithm' => [['/keys/0/algorithm schema.enum'], self::document(['keys' => [$key('a', 'none')]])];
        yield 'a shared secret' => [['/keys/0/algorithm schema.enum'], self::document(['keys' => [$key('a', 'HS256')]])];
        yield 'no PEM' => [['/keys/0/public_key schema.pattern'], self::document(['keys' => [$key('a', pem: 'file:///etc/passwd')]])];
        yield 'an address of keys' => [['/jwks_uri schema.additionalProperties'], self::document(['jwks_uri' => 'https://login.north.example/keys'])];
        yield 'no profile' => [['/profiles schema.minItems'], self::document(['profiles' => []])];
        yield 'twenty profiles' => [[], self::document(['profiles' => self::names(20), 'profile_claim' => 'p'])];
        yield 'too many profiles' => [['/profiles schema.maxItems'], self::document(['profiles' => self::names(21), 'profile_claim' => 'p'])];
        yield 'a profile twice' => [['/profiles/1 issuer.repeated'], self::document(['profiles' => ['a', 'a'], 'profile_claim' => 'p'])];
        yield 'several profiles and no claim' => [['/profile_claim issuer.profile_claim_missing'], self::document(['profiles' => ['a', 'b']])];
        yield 'values from nowhere and from two places' => [
            ['/values/a issuer.value_not_clear', '/values/b issuer.value_not_clear', '/values/c issuer.value_not_clear', '/values/d issuer.value_not_clear'],
            self::document(['values' => ['a' => new \stdClass(), 'b' => ['fixed' => 1, 'claim' => 'x'], 'c' => ['fixed' => null], 'd' => ['fixed' => ['north']]]]),
        ];
        yield 'a life that is too long' => [['/longest_life schema.maximum'], self::document(['longest_life' => 3601])];
        yield 'no life' => [['/longest_life schema.minimum'], self::document(['longest_life' => 0])];
        yield 'a moment without an offset' => [['/issued_after mapping.constructor'], self::document(['issued_after' => '2026-12-31T12:00:00'])];
        yield 'a name with a space' => [['/issuer schema.pattern'], self::document(['issuer' => 'the north'])];
        yield 'a member twice' => [['/issuer source.repeated_key'], '{"issuer": "a", "issuer": "b"}'];
    }

    public function testAPrivateKeyIsRefusedWithoutBeingRepeated(): void
    {
        // GIVEN
        $private = "-----BEGIN PRIVATE KEY-----\nTESTKEYTHATISPRIVATE\n-----END PRIVATE KEY-----\n";

        foreach ([$private, $private . self::KEY, self::KEY . $private, strtr($private, ['PRIVATE KEY' => 'EC PRIVATE KEY'])] as $pem) {
            // WHEN
            try {
                new AccessDocuments()->issuer(self::document(['keys' => [['id' => 'a', 'algorithm' => 'ES256', 'public_key' => $pem]]]));
                self::fail('It was taken.');
            } catch (IssuerNotValid $refusal) {
                // THEN
                self::assertSame(['/keys/0/public_key schema.pattern'], self::said($refusal->findings));
                self::assertStringNotContainsString('TESTKEY', $refusal->getMessage() . $refusal->findings->errors[0]->message);
            }
        }
    }

    #[TestWith([ClaimName::class, '', false])]
    #[TestWith([ClaimName::class, 'a', true])]
    #[TestWith([ClaimName::class, 'a b', false])]
    #[TestWith([ClaimName::class, "a\n", false])]
    #[TestWith([ClaimName::class, 'ż', false])]
    #[TestWith([PublicKey::class, 'x' . self::KEY, false])]
    #[TestWith([PublicKey::class, self::KEY . 'x', false])]
    #[TestWith([PublicKey::class, self::KEY . self::KEY, false])]
    #[TestWith([PublicKey::class, self::KEY . "\n", true])]
    #[TestWith([IssuerName::class, 'north:south', false])]
    #[TestWith([IssuerName::class, 'partner_north', true])]
    public function testATextHasItsForm(string $class, string $text, bool $accepted): void
    {
        self::assertSame($accepted, self::isAccepted($class, $text));
    }

    public function testATextHasItsLength(): void
    {
        $pem = static fn(int $length): string => strtr("-----BEGIN PUBLIC KEY-----\n*\n-----END PUBLIC KEY-----", ['*' => str_repeat('A', $length - 52)]);

        self::assertSame([true, false], [self::isAccepted(ClaimName::class, str_repeat('a', 200)), self::isAccepted(ClaimName::class, str_repeat('a', 201))]);
        self::assertSame([2000, true, false], [\strlen($pem(2000)), self::isAccepted(PublicKey::class, $pem(2000)), self::isAccepted(PublicKey::class, $pem(2001))]);
    }

    #[TestWith([1, true])]
    #[TestWith([3600, true])]
    #[TestWith([0, false])]
    #[TestWith([3601, false])]
    public function testALifeHasLimits(int $seconds, bool $accepted): void
    {
        self::assertSame($accepted, self::isAccepted(LongestLife::class, $seconds));
    }

    #[TestWith(['a.b.c', true])]
    #[TestWith(['a-_Z9.b.c', true])]
    #[TestWith(['a.b', false])]
    #[TestWith(['a.b.', false])]
    #[TestWith(['.b.c', false])]
    #[TestWith(['a.b.c.d', false])]
    #[TestWith(['a=.b.c', false])]
    #[TestWith(["a.b.c\n", false])]
    #[TestWith([' a.b.c', false])]
    public function testASignedTokenHasThreeParts(string $text, bool $accepted): void
    {
        self::assertSame([$accepted, true], [self::isAccepted(SignedTokenText::class, $text), SignedTokenText::isMeant($text)]);
    }

    public function testASignedTokenIsNotTooLong(): void
    {
        // GIVEN
        $longest = 'a.b.' . str_repeat('c', 8188);

        // THEN
        self::assertSame([true, false], [self::isAccepted(SignedTokenText::class, $longest), self::isAccepted(SignedTokenText::class, $longest . 'c')]);
        self::assertSame([false, true], [SignedTokenText::isTooLong($longest), SignedTokenText::isTooLong($longest . 'c')]);
        self::assertFalse(SignedTokenText::isMeant(str_repeat('a', 43)));
    }

    public function testAClaimThatIsNullIsThere(): void
    {
        // GIVEN
        $claims = new Claims(['a' => null, 'b' => [1], '7' => 'x']);

        // THEN
        self::assertSame([true, true, false], array_map(static fn(string $name): bool => $claims->has(new ClaimName($name)), ['a', '7', 'c']));
        self::assertSame([null, [1], 'x', null], array_map(static fn(string $name): mixed => $claims->of(new ClaimName($name)), ['a', 'b', '7', 'c']));
    }

    public function testKeysAreFoundByTheirIdAlone(): void
    {
        // GIVEN
        $key = static fn(string $id): IssuerKey => new IssuerKey(new KeyId($id), KeyAlgorithm::Es256, new PublicKey(self::KEY));
        $keys = new IssuerKeys($key('a'), $key('b'));

        // THEN
        self::assertSame(['b', null], [$keys->of(new KeyId('b'))?->id->value, $keys->of(new KeyId('B'))]);
        self::assertRefused(static fn(): IssuerKeys => new IssuerKeys());
        self::assertRefused(static fn(): IssuerKeys => new IssuerKeys($key('a'), $key('a')));
        self::assertRefused(static fn(): IssuerKeys => new IssuerKeys(...array_map($key, ['a', 'b', 'c', 'd', 'e', 'f'])));
        self::assertCount(5, iterator_to_array(new IssuerKeys(...array_map($key, ['a', 'b', 'c', 'd', 'e']))));
    }

    public function testOnlyTheNamedProfilesAreGiven(): void
    {
        // GIVEN
        $names = static fn(int $count): array => array_map(static fn(string $name): ProfileName => new ProfileName($name), self::names($count));
        $profiles = new IssuedProfiles(...$names(2));

        // THEN
        self::assertSame(['p2', null, null, null], [$profiles->named('p2')?->value, $profiles->named('P2'), $profiles->named(['p2']), $profiles->named(null)]);
        self::assertSame([null, 'p1'], [$profiles->only(), new IssuedProfiles(...$names(1))->only()?->value]);
        self::assertRefused(static fn(): IssuedProfiles => new IssuedProfiles());
        self::assertRefused(static fn(): IssuedProfiles => new IssuedProfiles(...$names(21)));
        self::assertRefused(static fn(): IssuedProfiles => new IssuedProfiles(...$names(1), ...$names(1)));
        self::assertCount(20, iterator_to_array(new IssuedProfiles(...$names(20))));
    }

    public function testAnIssuerOfSeveralProfilesNamesTheClaim(): void
    {
        self::assertRefused(static fn(): Issuer => self::issuer(self::document(['profiles' => ['a', 'b']])));
    }

    public function testAValueComesFromOnePlace(): void
    {
        // GIVEN
        $unit = new ParameterName('unit');
        $source = new ValueSource($unit, new ClaimName('a'));

        // THEN
        self::assertSame($source, new ValueSources($source)->of(new ParameterName('unit')));
        self::assertNull(new ValueSources($source)->of(new ParameterName('units')));
        self::assertRefused(static fn(): ValueSources => new ValueSources($source, $source));

        foreach ([new ValueSourceDocument(), new ValueSourceDocument(1, new ClaimName('a')), new ValueSourceDocument(['a']), new ValueSourceDocument(['a'], new ClaimName('a'))] as $document) {
            self::assertFalse($document->saysOneThing());
            self::assertRefused(static fn(): ValueSource => $document->of($unit));
        }

        self::assertSame([true, true], [new ValueSourceDocument(false)->saysOneThing(), new ValueSourceDocument(claim: new ClaimName('a'))->saysOneThing()]);
    }

    /** @param array<string, mixed>|null $former */
    #[DataProvider('replaced')]
    public function testItSaysWhetherAnythingIsNew(bool $same, ?array $former): void
    {
        // GIVEN
        $new = self::issuer(self::document(['values' => ['unit' => ['fixed' => 1]]]));

        // THEN
        self::assertSame($same, new ReplacedIssuer(new RevisionNumber(3), $former === null ? null : self::issuer(self::document($former)))->saysTheSameAs($new));
    }

    /** @return iterable<string, array{bool, array<string, mixed>|null}> */
    public static function replaced(): iterable
    {
        yield 'the same' => [true, ['values' => ['unit' => ['fixed' => 1]], 'longest_life' => 900]];
        yield 'another value' => [false, ['values' => ['unit' => ['fixed' => 2]]]];
        yield 'a text instead of a number' => [false, ['values' => ['unit' => ['fixed' => '1']]]];
        yield 'one that cannot be understood' => [false, null];
    }

    /** @param array<string, mixed> $members */
    private static function document(array $members = []): string
    {
        return json_encode($members + [
            'description' => 'A.',
            'issuer' => 'north',
            'audience' => 'store',
            'keys' => [['id' => 'a', 'algorithm' => 'ES256', 'public_key' => self::KEY]],
            'profiles' => ['partner'],
            'actor_claim' => 'sub',
        ], \JSON_THROW_ON_ERROR);
    }

    private static function issuer(string $document): Issuer
    {
        return new AccessDocuments()->issuer($document)->named(new IssuerName('north'), new RevisionNumber(3), new Authorship(new CallerIdentity('anna'), new \DateTimeImmutable('2026-12-31 12:00:00')));
    }

    /** @return list<string> */
    private static function names(int $count): array
    {
        return array_map(static fn(int $number): string => 'p' . $number, range(1, $count));
    }

    /** @return list<string> */
    private static function said(ErrorReport $findings): array
    {
        return array_map(static fn(MappingError $finding): string => $finding->pointer->toString() . ' ' . $finding->code, $findings->errors);
    }

    private static function isAccepted(string $class, string|int $value): bool
    {
        \assert(class_exists($class));

        try {
            new $class($value);

            return true;
        } catch (NameNotValid|ValueNotValid) {
            return false;
        }
    }

    /** @param \Closure(): object $made */
    private static function assertRefused(\Closure $made): void
    {
        try {
            $made();
            $refusal = null;
        } catch (ValueNotValid $refusal) {
        }

        self::assertNotNull($refusal);
    }
}
