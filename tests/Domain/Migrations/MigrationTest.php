<?php

declare(strict_types=1);

namespace App\Tests\Domain\Migrations;

use App\Domain\Migrations\EmptiedFields;
use App\Domain\Migrations\Exception\MigrationAlreadySwitched;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\Migrations;
use App\Domain\Migrations\MigrationState;
use App\Domain\Migrations\WatchedChanges;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MigrationTest extends TestCase
{
    private const string ID = '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11';

    public function testItCopiesObjectsInPortionsAndSwitches(): void
    {
        // GIVEN
        $migration = self::migration();
        $watched = WatchedChanges::none()->with(new TypeName('unit'), new ChangeNumber(7))->with(new TypeName('book'), null);

        // THEN
        self::assertSame([MigrationState::Waiting, null, '1.4', 2, true, false], [$migration->state, $migration->total, $migration->from->toString(), $migration->to()->value, $migration->hasTables, $migration->isCopyingAfter(null)]);

        // WHEN
        $migration->begin(3, $watched);

        // THEN
        self::assertSame([MigrationState::Copying, 3, $watched], [$migration->state, $migration->total, $migration->watched]);
        self::assertTrue($migration->isCopyingAfter(null));
        self::assertFalse($migration->isCopyingAfter(self::object(1)));

        // WHEN
        $migration->advance(self::object(1), 2, 0, EmptiedFields::none()->plus(new FieldPath('a')));
        $migration->advance(self::object(2), 1, 0, EmptiedFields::none()->plus(new FieldPath('a'), 2)->plus(new FieldPath('p.b')));

        // THEN
        self::assertSame([3, 0, ['a' => 3, 'p.b' => 1]], [$migration->copied, $migration->failed, iterator_to_array($migration->emptied)]);
        self::assertTrue($migration->isCopyingAfter(self::object(2)));
        self::assertFalse($migration->isCopyingAfter(self::object(1)));
        self::assertFalse($migration->isCopyingAfter(null));

        // WHEN
        $migration->finishCopying();

        // THEN
        self::assertSame([MigrationState::Completing, null], [$migration->state, $migration->obstacle]);
        self::assertFalse($migration->isCopyingAfter(self::object(2)));

        // WHEN
        $migration->switchOver(new \DateTimeImmutable('2026-12-31 10:00:00'));

        // THEN
        self::assertSame([MigrationState::Switched, '2026-12-31'], [$migration->state, $migration->ended?->format('Y-m-d')]);
    }

    public function testOneObjectThatDoesNotPassBlocksIt(): void
    {
        // GIVEN
        $migration = self::at(MigrationState::Copying);

        // WHEN
        $migration->advance(self::object(1), 4, 1, EmptiedFields::none());
        $migration->advance(self::object(2), 0, 1, EmptiedFields::none());
        $migration->finishCopying();

        // THEN
        self::assertSame([MigrationState::Blocked, 4, 2, 'There are objects that do not pass.'], [$migration->state, $migration->copied, $migration->failed, $migration->obstacle]);
    }

    public function testObjectsThatAreInEachOthersWayWereCopiedToo(): void
    {
        // GIVEN
        $migration = self::at(MigrationState::Copying);
        $migration->advance(self::object(1), 5, 1, EmptiedFields::none());

        // WHEN
        $migration->reject(2);
        $migration->reject(1);

        // THEN
        self::assertTrue($migration->isCopyingAfter(self::object(1)));
        self::assertSame([2, 4], [$migration->copied, $migration->failed]);

        // WHEN
        $migration->finishCopying();

        // THEN
        self::assertSame(MigrationState::Blocked, $migration->state);
    }

    public function testObjectsThatDoNotPassAnyMoreWereCopied(): void
    {
        // GIVEN
        $migration = self::at(MigrationState::Copying);
        $migration->advance(self::object(1), 4, 0, EmptiedFields::none());
        $migration->finishCopying();
        $other = clone $migration;

        // WHEN
        $migration->block('Something is in the way.', 3);
        $other->block('The type "unit" is not there.');

        // THEN
        self::assertSame([MigrationState::Blocked, 1, 3, 'Something is in the way.'], [$migration->state, $migration->copied, $migration->failed, $migration->obstacle]);
        self::assertSame([MigrationState::Blocked, 4, 0, 'The type "unit" is not there.'], [$other->state, $other->copied, $other->failed, $other->obstacle]);
    }

    #[TestWith([MigrationState::Waiting])]
    #[TestWith([MigrationState::Copying])]
    #[TestWith([MigrationState::Completing])]
    #[TestWith([MigrationState::Blocked])]
    public function testItCanBeAbandonedUntilItSwitches(MigrationState $state): void
    {
        // GIVEN
        $migration = self::at($state);
        $now = new \DateTimeImmutable('2026-12-31');

        // WHEN
        $isAbandoned = $migration->abandon($now);
        $again = $migration->abandon(new \DateTimeImmutable('2027-01-01'));

        // THEN
        self::assertSame([true, false], [$isAbandoned, $again]);
        self::assertSame([MigrationState::Abandoned, $now], [$migration->state, $migration->ended]);
    }

    public function testOneThatHasSwitchedIsNotAbandoned(): void
    {
        // GIVEN
        $migration = self::at(MigrationState::Switched);

        // THEN
        $this->expectException(MigrationAlreadySwitched::class);
        $this->expectExceptionMessage(self::ID);

        // WHEN
        $migration->abandon(new \DateTimeImmutable('2026-12-31'));
    }

    /** @param \Closure(Migration): void $step */
    #[DataProvider('steps')]
    public function testNothingIsDoneOutOfItsOrder(\Closure $step, MigrationState $needed): void
    {
        foreach (MigrationState::cases() as $state) {
            if ($state === $needed) {
                continue;
            }

            try {
                // WHEN
                $step(self::at($state));
                self::fail('It was accepted.');
            } catch (\LogicException $refusal) {
                // THEN
                self::assertSame(\sprintf('A migration that is %s cannot do what comes after "%s".', $state->value, $needed->value), $refusal->getMessage());
            }
        }
    }

    /** @return iterable<string, array{\Closure(Migration): void, MigrationState}> */
    public static function steps(): iterable
    {
        yield 'to begin' => [static fn(Migration $one) => $one->begin(1, WatchedChanges::none()), MigrationState::Waiting];
        yield 'to copy' => [static fn(Migration $one) => $one->advance(self::object(1), 1, 0, EmptiedFields::none()), MigrationState::Copying];
        yield 'to reject what was copied' => [static fn(Migration $one) => $one->reject(1), MigrationState::Copying];
        yield 'to end copying' => [static fn(Migration $one) => $one->finishCopying(), MigrationState::Copying];
        yield 'to block' => [static fn(Migration $one) => $one->block('No.'), MigrationState::Completing];
        yield 'to switch' => [static fn(Migration $one) => $one->switchOver(new \DateTimeImmutable()), MigrationState::Completing];
    }

    #[TestWith([MigrationState::Waiting, '2026-12-31', true, false])]
    #[TestWith([MigrationState::Copying, '2026-12-31', true, false])]
    #[TestWith([MigrationState::Completing, '2026-12-31', true, false])]
    #[TestWith([MigrationState::Blocked, '2027-12-31', false, false])]
    #[TestWith([MigrationState::Abandoned, '2026-12-31', true, true])]
    #[TestWith([MigrationState::Switched, '2027-01-06 23:59:59', false, false])]
    #[TestWith([MigrationState::Switched, '2027-01-07', true, true])]
    public function testWhatIsLeftToDoIsKnown(MigrationState $state, string $now, bool $isOpen, bool $leavesTables): void
    {
        // GIVEN
        $migration = self::at($state);
        $now = new \DateTimeImmutable($now);

        // THEN
        self::assertSame([$isOpen, $leavesTables], [$migration->isOpen($now), $migration->leavesTables($now)]);

        // WHEN
        $migration->forgetTables();

        // THEN
        self::assertFalse($migration->leavesTables($now));
        self::assertFalse($migration->hasTables);
    }

    public function testMigrationsAreGivenOneByOne(): void
    {
        // GIVEN
        $migration = self::migration();
        $migrations = new Migrations(...['x' => $migration]);

        // THEN
        self::assertSame([$migration], iterator_to_array($migrations));
        self::assertCount(1, $migrations);
    }

    public function testObjectsAreCountedByField(): void
    {
        self::assertSame(['a' => 6, 'b' => 1], iterator_to_array(EmptiedFields::none()->plus(new FieldPath('b'))->plus(new FieldPath('a'), 5)->plus(new FieldPath('a'))));
    }

    public function testChangesAreWatchedByType(): void
    {
        // GIVEN
        $number = new ChangeNumber(7);

        // THEN
        self::assertSame(['unit' => $number, 'book' => null], iterator_to_array(WatchedChanges::none()->with(new TypeName('book'), $number)->with(new TypeName('book'), null)->with(new TypeName('unit'), $number)));
    }

    #[TestWith(['0195C1A2-7b3e-7f10-9c44-2a6d5e8f0b11'])]
    #[TestWith(['0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11x'])]
    #[TestWith(["0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11\n"])]
    #[TestWith(['x0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11'])]
    public function testItsIdIsAUuid(string $wrong): void
    {
        // THEN
        self::assertSame(self::ID, new MigrationId(self::ID)->value);
        $this->expectException(ValueNotValid::class);
        $this->expectExceptionMessage(\sprintf('"%s" is not a UUID in lowercase.', $wrong));

        // WHEN
        new MigrationId($wrong);
    }

    private static function migration(): Migration
    {
        return Migration::of(new MigrationId(self::ID), new TypeName('contract'), new TypeVersion(new MajorVersion(1), new MinorVersion(4)), new \DateTimeImmutable('2026-12-30'));
    }

    private static function at(MigrationState $state): Migration
    {
        $migration = self::migration();

        if ($state === MigrationState::Abandoned) {
            $migration->abandon(new \DateTimeImmutable('2026-12-31'));
        } elseif ($state !== MigrationState::Waiting) {
            $migration->begin(5, WatchedChanges::none());

            if ($state !== MigrationState::Copying) {
                $migration->finishCopying();

                if ($state === MigrationState::Blocked) {
                    $migration->block('Something is in the way.');
                } elseif ($state === MigrationState::Switched) {
                    $migration->switchOver(new \DateTimeImmutable('2026-12-31'));
                }
            }
        }

        return $migration;
    }

    private static function object(int $number): ObjectId
    {
        return new ObjectId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', $number));
    }
}
