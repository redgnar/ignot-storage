<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Objects\ChangeNumber;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeVersion;
use App\Domain\Types\VersionBeginning;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TypeHistoryTest extends TestCase
{
    #[TestWith([1, '1.0'])]
    #[TestWith([4, '1.0'])]
    #[TestWith([5, '1.2'])]
    #[TestWith([9, '1.2'])]
    #[TestWith([10, '2.0'])]
    #[TestWith([1000, '2.0'])]
    public function testAChangeBelongsToTheVersionThatWasThere(int $change, string $version): void
    {
        self::assertSame($version, self::history([[1, 0, null], [1, 1, 4], [1, 2, 4], [2, 0, 9]])->at(new ChangeNumber($change))->toString());
    }

    public function testAVersionThatBeganBeforeAnyChangeHasTheFirstOne(): void
    {
        self::assertSame('1.1', self::history([[1, 0, null], [1, 1, null]])->at(new ChangeNumber(1))->toString());
        self::assertSame('1.0', self::history([[1, 0, null], [1, 1, 1]])->at(new ChangeNumber(1))->toString());
    }

    public function testNoChangeIsOlderThanTheFirstVersion(): void
    {
        // THEN
        $this->expectException(\LogicException::class);
        self::history([[1, 0, 5]])->at(new ChangeNumber(5));
    }

    public function testTheVersionsAreAListHoweverTheyAreGiven(): void
    {
        // WHEN
        $history = new TypeHistory(first: self::beginning(1, 0), second: self::beginning(1, 1));

        // THEN
        self::assertSame('1.1', $history->newest()->toString());
    }

    public function testAFieldIsFollowedThroughEveryLaterMajorVersion(): void
    {
        // GIVEN
        $history = new TypeHistory(
            self::beginning(1, 0),
            self::beginning(2, 0, ['a' => 'b', 'b' => 'a', 'gone' => null, 'x' => 'seat.x']),
            self::beginning(2, 1),
            self::beginning(3, 0, ['b' => null, 'seat.x' => 'y', 'c' => 'd']),
        );
        $places = static fn(int $major): array => array_map(
            static fn(string $path): ?string => $history->successionFrom(new MajorVersion($major))->of(new FieldPath($path))?->value,
            ['a', 'b', 'gone', 'x', 'c', 'stays'],
        );

        // THEN
        self::assertSame([null, 'a', null, 'y', 'd', 'stays'], $places(1));
        self::assertSame(['a', null, 'gone', 'x', 'd', 'stays'], $places(2));
        self::assertSame(['a', 'b', 'gone', 'x', 'c', 'stays'], $places(3));
        self::assertSame('3.0', $history->newest()->toString());
        self::assertSame(['1.0', '2.0', '2.1', '3.0'], array_map(static fn(VersionBeginning $one): string => $one->version->toString(), iterator_to_array($history)));
        self::assertSame(['a', 'b', 'gone', 'x', 'seat.x', 'c'], array_keys(iterator_to_array($history->successionFrom(new MajorVersion(1)))));
    }

    /** @param non-empty-list<array{int, int, int|null}> $versions */
    private static function history(array $versions): TypeHistory
    {
        return new TypeHistory(...array_map(static fn(array $one): VersionBeginning => self::beginning($one[0], $one[1], after: $one[2]), $versions));
    }

    /** @param array<string, string|null> $became */
    private static function beginning(int $major, int $minor, array $became = [], ?int $after = null): VersionBeginning
    {
        return new VersionBeginning(
            new TypeVersion(new MajorVersion($major), new MinorVersion($minor)),
            $after === null ? null : new ChangeNumber($after),
            new FieldSuccession(array_map(static fn(?string $path): ?FieldPath => $path === null ? null : new FieldPath($path), $became)),
        );
    }
}
