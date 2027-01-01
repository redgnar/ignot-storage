<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Domain\Migrations\Migration;

/** Something that does not work, as opposed to being slow. */
final readonly class Trouble
{
    /**
     * @param \DateTimeImmutable|null $since when the command ran last, null when that was never, or when the migration was sent
     * @param int $waiting how many tokens have ended or migrations wait, when it is about those
     */
    private function __construct(public TroubleKind $kind, public ?StoreCommand $command, public ?Migration $migration, public ?\DateTimeImmutable $since, public int $waiting) {}

    public static function notRun(StoreCommand $command, ?\DateTimeImmutable $last, int $waiting = 0): self
    {
        return new self(TroubleKind::NotRun, $command, null, $last, $waiting);
    }

    public static function failed(StoreCommand $command, \DateTimeImmutable $at): self
    {
        return new self(TroubleKind::RunFailed, $command, null, $at, 0);
    }

    public static function ofMigration(TroubleKind $kind, Migration $migration): self
    {
        return new self($kind, null, $migration, $migration->created, 0);
    }
}
