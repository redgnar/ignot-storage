<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Port\CommandRuns;
use App\Application\Diagnostics\Port\StoredAmounts;
use App\Application\Files\TypesWithFiles;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\Type;
use Psr\Clock\ClockInterface;

final readonly class FindTroubles
{
    /** More ended tokens than these are not counted. */
    private const int MOST_TOKENS = 1000;

    public function __construct(private CommandRuns $runs, private StoredAmounts $amounts, private TypesWithFiles $typesWithFiles, private MigrationRepository $migrations, private ClockInterface $clock) {}

    /**
     * @param list<Type> $types
     *
     * @return list<Trouble>
     */
    public function __invoke(array $types): array
    {
        $troubles = [];

        foreach ($types as $type) {
            $migration = $type->migration === null ? null : $this->migrations->find($type->definition->name, $type->migration);

            if ($migration !== null && ($migration->state === MigrationState::Blocked || $migration->trouble !== null)) {
                $troubles[] = Trouble::ofMigration($migration->state === MigrationState::Blocked ? TroubleKind::MigrationBlocked : TroubleKind::MigrationBreaksOff, $migration);
            }
        }

        $breaksOff = $troubles !== [];
        // Before there was anything to do, nobody had to run them.
        $begun = $types === [] ? $this->clock->now() : min(array_map(static fn(Type $type): \DateTimeImmutable => $type->createdAt, $types));

        foreach (StoreCommand::cases() as $command) {
            $pause = $this->clock->now()->modify('-' . $command->longestPause());
            $last = $this->runs->last($command);
            $waiting = $this->waiting($command, $pause, $last);

            if ($waiting === null) {
                continue;
            }

            if (($last->at ?? $begun) < $pause) {
                $troubles[] = Trouble::notRun($command, $last?->at, $waiting);
            } elseif ($last?->hasFailed === true && !($command === StoreCommand::RunMigrations && $breaksOff)) {
                $troubles[] = Trouble::failed($command, $last->at);
            }
        }

        return $troubles;
    }

    /** @return int|null what waits for it, as far as that can be counted, null when nobody needs it at the moment */
    private function waiting(StoreCommand $command, \DateTimeImmutable $pause, ?CommandRun $last): ?int
    {
        $isNeeded = match ($command) {
            StoreCommand::RefreshTables, StoreCommand::CheckTypes => true,
            StoreCommand::PurgeFiles, StoreCommand::CheckFiles => iterator_to_array($this->typesWithFiles, false) !== [],
            // RoadRunner starts it, and a store can also be run without.
            StoreCommand::MeasureUpkeep => $last !== null,
            StoreCommand::PurgeAccessTokens, StoreCommand::RunMigrations => null,
        };
        $waiting = match ($command) {
            StoreCommand::PurgeAccessTokens => $this->amounts->tokensEndedBefore($pause, self::MOST_TOKENS),
            StoreCommand::RunMigrations => \count(array_filter(iterator_to_array($this->migrations->open($this->clock->now()), false), static fn(Migration $one): bool => ($one->ended ?? $one->created) < $pause)),
            default => 0,
        };

        return $isNeeded ?? $waiting > 0 ? $waiting : null;
    }
}
