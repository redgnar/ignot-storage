<?php

declare(strict_types=1);

namespace App\Application\Metrics;

use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;

/** How far the last migration of a type is. */
final readonly class MigrationMeasure
{
    /** @param int|null $total null until the objects are counted */
    public function __construct(public TypeName $type, public MigrationState $state, private ?int $total, private int $copied, private int $failed) {}

    public function isOver(): bool
    {
        return \in_array($this->state, [MigrationState::Switched, MigrationState::Abandoned], true);
    }

    public function copied(): int
    {
        return $this->isOver() ? 0 : $this->copied;
    }

    public function failed(): int
    {
        return $this->isOver() ? 0 : $this->failed;
    }

    public function left(): int
    {
        return $this->isOver() ? 0 : max(0, ($this->total ?? 0) - $this->copied - $this->failed);
    }
}
