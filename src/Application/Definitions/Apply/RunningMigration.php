<?php

declare(strict_types=1);

namespace App\Application\Definitions\Apply;

use App\Domain\Migrations\MigrationId;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;

/** How far a migration is. */
final readonly class RunningMigration
{
    /**
     * @param int|null $objects how many there are, null until somebody counted them
     * @param string|null $obstacle why it is blocked, or why its last run got no further
     */
    public function __construct(
        public TypeName $type,
        public MigrationId $id,
        public MigrationState $state,
        public int $copied,
        public ?int $objects,
        public ?string $obstacle,
    ) {}

    public function isSwitched(): bool
    {
        return $this->state === MigrationState::Switched;
    }

    /** Whether it will never switch. */
    public function hasStopped(): bool
    {
        return \in_array($this->state, [MigrationState::Blocked, MigrationState::Abandoned], true);
    }
}
