<?php

declare(strict_types=1);

namespace App\Tests\Application\Access\Issuer;

use App\Application\Access\Issuer\CheckClaims;
use App\Application\Access\Issuer\FindSignedAccess;
use App\Application\Access\RefusalReason;
use App\Domain\Access\Issuer\IssuerKeys;
use App\Domain\Access\Issuer\LongestLife;
use App\Domain\Access\Issuer\SignedTokenText;
use App\Infrastructure\Access\LcobucciSignedTokens;
use App\Tests\Application\Access\Issuer\Fake\InMemoryIssuerReader;
use App\Tests\TokenSigner;
use Symfony\Component\Clock\MockClock;

/** docs/issuers.md: its examples work, and its numbers and refusals are those of the code. */
final class DocumentedIssuerTest extends IssuersTestCase
{
    public function testTheDocumentedTokenOpensTheStoreForTheDocumentedIssuer(): void
    {
        // GIVEN
        [$login, $claims, $partner] = $this->examples();
        $signer = TokenSigner::es256();
        $this->save('unit_reader', '{"description": "A.", "parameters": ["unit"], "types": {"contract": {"filter": "unit == given.unit"}}}');
        $this->save('workshop', '{"description": "B.", "parameters": ["workshop"], "types": {"contract": {"filter": "place.city == given.workshop"}}}');
        $this->registerExample('login', $login, $signer);
        $this->registerExample('partner_north', $partner, $signer);

        // WHEN
        $access = new FindSignedAccess(new LcobucciSignedTokens(), new InMemoryIssuerReader($this->issuers, $this->profiles), new CheckClaims(new MockClock('@1798761700')))(new SignedTokenText($signer->sign($claims, ['kid' => '2027-01'])));

        // THEN
        self::assertSame(['unit_reader', 'login:u-17'], [$access->profile->name->value, $access->grant->actor->value]);
    }

    public function testTheDocumentedLimitsAreThoseOfTheCode(): void
    {
        foreach ([
            \sprintf('%d unless it is given, and %d at most', LongestLife::USUAL, LongestLife::MAX),
            \sprintf('at most %d characters', SignedTokenText::MAX_BYTES),
            \sprintf('%d seconds of difference', CheckClaims::CLOCKS),
            \sprintf('1 to %d **public** keys', IssuerKeys::MAX),
        ] as $limit) {
            self::assertStringContainsString($limit, self::document());
        }
    }

    public function testEveryReasonASignedTokenHasIsExplained(): void
    {
        // GIVEN
        $others = [RefusalReason::NoToken, RefusalReason::TokenInTwoPlaces, RefusalReason::TokenUnknown, RefusalReason::TokenForOneFile, RefusalReason::TypeNotReadable, RefusalReason::ChangesNotReadable, RefusalReason::UnknownApplication];

        // WHEN
        preg_match_all('/^\| `(an? [^`]+|the token [^`]+)` \|/m', self::document(), $explained);

        // THEN
        $reasons = array_diff(array_column(RefusalReason::cases(), 'value'), array_column($others, 'value'));
        sort($reasons);
        sort($explained[1]);
        self::assertSame($reasons, $explained[1]);
    }

    private function registerExample(string $name, string $document, TokenSigner $signer): void
    {
        $members = json_decode($document, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($members);
        $members['keys'] = [$signer->registered('2027-01')];
        $this->register($members, $name);
    }

    /** @return list<string> */
    private function examples(): array
    {
        self::assertSame(3, preg_match_all('/```json\n(.+?)```/s', self::document(), $examples));

        return $examples[1];
    }

    private static function document(): string
    {
        $content = file_get_contents(\dirname(__DIR__, 4) . '/docs/issuers.md');
        self::assertIsString($content);

        return $content;
    }
}
