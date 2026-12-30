<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\ValueNotValid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ObjectValuesTest extends TestCase
{
    public function testAnIdIsKeptInLowercase(): void
    {
        self::assertSame('0195c1a2-7b3e-7f10-bc44-2a6d5e8f0b11', new ObjectId('0195C1A2-7B3E-7F10-BC44-2A6D5E8F0B11')->value);
    }

    #[DataProvider('identities')]
    public function testAnIdentityIsPrintable(string $identity): void
    {
        self::assertSame($identity, new CallerIdentity($identity)->value);
    }

    /** @return iterable<array{string}> */
    public static function identities(): iterable
    {
        yield 'one character' => ['a'];
        yield 'with spaces inside' => ['billing service/~!'];
        yield 'the longest' => [str_repeat('a', 200)];
    }

    public function testAnExpectedRevisionIsMetOnlyByTheSameOne(): void
    {
        // GIVEN
        new ExpectedRevision(0)->check(null);
        new ExpectedRevision(2_147_483_647)->check(new RevisionNumber(2_147_483_647));

        // THEN
        $this->expectException(UnexpectedRevision::class);
        $this->expectExceptionMessage('Revision 1 was expected, and there is no such object.');

        // WHEN
        new ExpectedRevision(1)->check(null);
    }

    public function testTheFirstChangeIsNumberOne(): void
    {
        self::assertSame(1, new ChangeNumber(1)->value);
    }

    public function testTheNextRevisionCanBeTheHighestOne(): void
    {
        self::assertSame(2_147_483_647, new RevisionNumber(2_147_483_646)->next()->value);
    }

    /** @param callable(): object $build */
    #[DataProvider('refused')]
    public function testAnythingElseIsRefused(string $why, callable $build): void
    {
        // THEN
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage($why);

        // WHEN
        $build();
    }

    /** @return iterable<string, array{string, callable(): object}> */
    public static function refused(): iterable
    {
        foreach ([
            'version 4' => '0195c1a2-7b3e-4f10-9c44-2a6d5e8f0b11',
            'another variant' => '0195c1a2-7b3e-7f10-cc44-2a6d5e8f0b11',
            'no dashes' => '0195c1a27b3e7f109c442a6d5e8f0b11',
            'a character before' => ' 0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11',
            'a character after' => "0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11\n",
        ] as $name => $id) {
            yield 'id: ' . $name => ['UUID of version 7', static fn() => new ObjectId($id)];
        }

        foreach (['nothing' => '', 'a space' => ' ', 'a space before' => ' a', 'a space after' => 'a ', 'a new line' => "a\n", 'not ASCII' => 'ą', 'too long' => str_repeat('a', 201)] as $name => $identity) {
            yield 'identity: ' . $name => ['1 to 200 printable', static fn() => new CallerIdentity($identity)];
        }

        yield 'an expected revision below 0' => ['between 0 and 2147483647', static fn() => new ExpectedRevision(-1)];
        yield 'an expected revision no column can hold' => ['between 0 and 2147483647', static fn() => new ExpectedRevision(2_147_483_648)];
        yield 'change 0' => ['at least 1', static fn() => new ChangeNumber(0)];
        yield 'revision 0' => ['between 1 and 2147483647', static fn() => new RevisionNumber(0)];
        yield 'a revision no column can hold' => ['between 1 and 2147483647', static fn() => new RevisionNumber(2_147_483_648)];
    }
}
