<?php

declare(strict_types=1);

namespace App\Tests\Domain\Access;

use App\Domain\Access\AccessGrant;
use App\Domain\Access\AccessToken;
use App\Domain\Access\AccessTokenHash;
use App\Domain\Access\AccessTokenText;
use App\Domain\Access\FileScope;
use App\Domain\Access\GivenValues;
use App\Domain\Access\ProfileName;
use App\Domain\Access\TokenLifetime;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeName;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AccessTokenTest extends TestCase
{
    #[TestWith([null, false, '2026-12-31 12:15:00'])]
    #[TestWith([null, true, '2026-12-31 12:01:00'])]
    #[TestWith([1, false, '2026-12-31 12:00:01'])]
    #[TestWith([86_400, false, '2027-01-01 12:00:00'])]
    #[TestWith([300, true, '2026-12-31 12:05:00'])]
    public function testATokenEnds(?int $seconds, bool $forAFile, string $end): void
    {
        // WHEN
        $token = self::issue($seconds, $forAFile);

        // THEN
        self::assertSame($end . '.000000', $token->endsAt->format('Y-m-d H:i:s.u'));
        self::assertTrue($token->isValidAt($token->endsAt->modify('-1 microsecond')));
        self::assertFalse($token->isValidAt($token->endsAt));
    }

    public function testATokenForAFileIsNeverValidForLonger(): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid('A token for one file is valid for at most 300 seconds.'));

        // WHEN
        self::issue(301, true);
    }

    #[TestWith([0])]
    #[TestWith([86_401])]
    public function testALifetimeHasLimits(int $seconds): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid('A token is valid for 1 to 86400 seconds.'));

        // WHEN
        new TokenLifetime($seconds);
    }

    public function testEveryTextIsAnotherOne(): void
    {
        // WHEN
        $texts = array_map(static fn(): string => AccessTokenText::random()->value, range(1, 200));

        // THEN
        self::assertCount(200, array_unique($texts));
        self::assertStringContainsString('-', implode('', $texts));
        self::assertStringContainsString('_', implode('', $texts));
    }

    public function testTheHashOfATextIsItsSha256(): void
    {
        self::assertSame('66d34fba71f8f450f7e45598853e53bfc23bbd129027cbb131a2f4ffd7878cd0', new AccessTokenText(str_repeat('a', 43))->hash()->value);
    }

    #[TestWith([42, ''])]
    #[TestWith([44, ''])]
    #[TestWith([42, '+'])]
    #[TestWith([43, "\n"])]
    public function testATextOfAnotherShapeIsRefusedWithoutBeingRepeated(int $length, string $end): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid('An access token has 43 characters: letters, digits, "-" and "_".'));

        // WHEN
        new AccessTokenText(str_repeat('a', $length) . $end);
    }

    #[TestWith([63, ''])]
    #[TestWith([65, ''])]
    #[TestWith([63, 'A'])]
    #[TestWith([64, "\n"])]
    public function testAHashOfAnotherShapeIsRefused(int $length, string $end): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);

        // WHEN
        new AccessTokenHash(str_repeat('a', $length) . $end);
    }

    private static function issue(?int $seconds, bool $forAFile): AccessToken
    {
        $only = new FileScope(new TypeName('contract'), new ObjectId('0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'), new FieldPath('scan'));

        return AccessToken::issue(
            new AccessTokenHash(str_repeat('0', 64)),
            new AccessGrant(new ProfileName('reader'), new GivenValues(), new CallerIdentity('u-17'), $forAFile ? $only : null),
            $seconds === null ? null : new TokenLifetime($seconds),
            new \DateTimeImmutable('2026-12-31 12:00:00.987654 UTC'),
        );
    }
}
