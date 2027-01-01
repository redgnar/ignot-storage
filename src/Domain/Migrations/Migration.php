<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Migrations\Exception\MigrationAlreadySwitched;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;

/** The way of all objects of a type to a new major version. Nobody writes them until it is over. */
final class Migration
{
    public const string TIME_TO_LOOK_UP = '7 days';

    /**
     * @param int|null $total how many objects there are to copy, null until somebody counted them
     * @param ObjectId|null $place the last object that was looked at
     * @param string|null $obstacle why it is blocked
     * @param string|null $trouble why the last run got no further, when there was one that did not
     * @param \DateTimeImmutable|null $ended when it switched or was abandoned
     * @param bool $hasTables whether tables may be there that nobody needs when it is over
     */
    public function __construct(
        public readonly MigrationId $id,
        public readonly TypeName $type,
        public readonly TypeVersion $from,
        public readonly \DateTimeImmutable $created,
        public private(set) MigrationState $state,
        public private(set) ?int $total,
        public private(set) int $copied,
        public private(set) int $failed,
        public private(set) EmptiedFields $emptied,
        public private(set) ?ObjectId $place,
        public private(set) WatchedChanges $watched,
        public private(set) ?string $obstacle,
        public private(set) ?\DateTimeImmutable $ended,
        public private(set) bool $hasTables,
        public readonly ?string $trouble = null,
    ) {}

    public static function of(MigrationId $id, TypeName $type, TypeVersion $from, \DateTimeImmutable $now): self
    {
        return new self($id, $type, $from, $now, MigrationState::Waiting, null, 0, 0, EmptiedFields::none(), null, WatchedChanges::none(), null, null, true);
    }

    public function to(): MajorVersion
    {
        return $this->from->nextMajor()->major;
    }

    /** @param WatchedChanges $watched of the types that objects may start to point at */
    public function begin(int $total, WatchedChanges $watched): void
    {
        $this->expect(MigrationState::Waiting);
        $this->state = MigrationState::Copying;
        $this->total = $total;
        $this->watched = $watched;
    }

    public function isCopyingAfter(?ObjectId $place): bool
    {
        return $this->state === MigrationState::Copying && $this->place?->value === $place?->value;
    }

    /** @param EmptiedFields $emptied in the objects that are copied now */
    public function advance(ObjectId $last, int $copied, int $failed, EmptiedFields $emptied): void
    {
        $this->expect(MigrationState::Copying);
        $this->place = $last;
        $this->copied += $copied;
        $this->failed += $failed;

        foreach ($emptied as $path => $objects) {
            $this->emptied = $this->emptied->plus(new FieldPath($path), $objects);
        }
    }

    /** @param int $failed how many of the copied objects do not pass because of each other */
    public function reject(int $failed): void
    {
        $this->expect(MigrationState::Copying);
        $this->copied -= $failed;
        $this->failed += $failed;
    }

    public function finishCopying(): void
    {
        $this->expect(MigrationState::Copying);
        $this->state = MigrationState::Completing;

        if ($this->failed > 0) {
            $this->block('There are objects that do not pass.');
        }
    }

    /** @param int $failed how many of the copied objects do not pass any more */
    public function block(string $obstacle, int $failed = 0): void
    {
        $this->expect(MigrationState::Completing);
        $this->state = MigrationState::Blocked;
        $this->obstacle = $obstacle;
        $this->copied -= $failed;
        $this->failed += $failed;
    }

    public function switchOver(\DateTimeImmutable $now): void
    {
        $this->expect(MigrationState::Completing);
        $this->state = MigrationState::Switched;
        $this->ended = $now;
    }

    /**
     * It can be sent again.
     *
     * @return bool whether it is abandoned now, and was not before
     *
     * @throws MigrationAlreadySwitched
     */
    public function abandon(\DateTimeImmutable $now): bool
    {
        if ($this->state === MigrationState::Switched) {
            throw MigrationAlreadySwitched::of($this->id);
        }

        if ($this->state === MigrationState::Abandoned) {
            return false;
        }

        $this->state = MigrationState::Abandoned;
        $this->ended = $now;

        return true;
    }

    /** Whether there is something left to do that needs nobody. */
    public function isOpen(\DateTimeImmutable $now): bool
    {
        return \in_array($this->state, [MigrationState::Waiting, MigrationState::Copying, MigrationState::Completing], true) || $this->leavesTables($now);
    }

    /** Whether nobody needs the tables any more that are not those of the type: its former ones, or the new ones of a migration that never switched. */
    public function leavesTables(\DateTimeImmutable $now): bool
    {
        return $this->hasTables && match ($this->state) {
            MigrationState::Abandoned => true,
            MigrationState::Switched => $this->ended <= $now->modify('-' . self::TIME_TO_LOOK_UP),
            default => false,
        };
    }

    public function forgetTables(): void
    {
        $this->hasTables = false;
    }

    private function expect(MigrationState $state): void
    {
        if ($this->state !== $state) {
            throw new \LogicException(\sprintf('A migration that is %s cannot do what comes after "%s".', $this->state->value, $state->value));
        }
    }
}
