<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Migrations\MigrationProgress;
use App\Application\Migrations\RunMigrations;
use App\Domain\Migrations\MigrationState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:migrations:run', 'Runs the migrations of the types that are waiting, and goes on with those that were interrupted')]
final class RunMigrationsCommand implements SignalableCommandInterface
{
    private const int SECONDS_BETWEEN_LOOKS = 5;

    private bool $isStopped = false;

    /** @var array<string, string> what was said last, by the ids of the migrations */
    private array $said = [];

    public function __construct(private readonly RunMigrations $runMigrations) {}

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return [\SIGINT, \SIGTERM];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): false
    {
        $this->isStopped = true;

        return false;
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('How many objects are copied in a second at most, 0 for no limit', name: 'objects-per-second')]
        int $objectsPerSecond = 0,
        #[Option('Goes on running, and looks for new migrations every 5 seconds')]
        bool $watch = false,
    ): int {
        if ($objectsPerSecond < 0) {
            $io->getErrorStyle()->writeln('The number of objects in a second is not negative.');

            return Command::INVALID;
        }

        do {
            $hasFailed = $this->run($io, $objectsPerSecond);
            $this->pause($watch ? self::SECONDS_BETWEEN_LOOKS : 0.0);
        } while ($watch && !$this->isStopped);

        return $hasFailed ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return bool whether a migration broke off */
    private function run(SymfonyStyle $io, int $objectsPerSecond): bool
    {
        $hasFailed = false;
        $since = microtime(true);
        $before = [];

        foreach (($this->runMigrations)() as $progress) {
            $migration = $progress->migration;
            $done = $migration->copied + $migration->failed;
            $this->say($io, $progress);
            $hasFailed = $hasFailed || $progress->failure !== null;

            if ($objectsPerSecond > 0) {
                $this->pause(($done - ($before[$migration->id->value] ?? $done)) / $objectsPerSecond - microtime(true) + $since);
            }

            if ($this->isStopped) {
                break;
            }

            $before[$migration->id->value] = $done;
            $since = microtime(true);
        }

        return $hasFailed;
    }

    /** Every migration when it reaches another state, and why one broke off. */
    private function say(SymfonyStyle $io, MigrationProgress $progress): void
    {
        $migration = $progress->migration;
        $name = \sprintf('%s %s', $migration->type->value, $migration->id->value);

        if ($progress->failure !== null) {
            $io->getErrorStyle()->writeln(\sprintf('%s broke off and is tried again by the next run: %s', $name, $progress->failure->getMessage()));

            return;
        }

        $line = \sprintf('%s: %s%s', $name, $migration->state->value, $migration->state === MigrationState::Waiting ? '' : \sprintf(', %d of %d objects copied, %d do not pass', $migration->copied, $migration->total ?? 0, $migration->failed));

        if (($this->said[$migration->id->value] ?? null) !== $migration->state->value) {
            $io->writeln($line . ($migration->obstacle === null ? '' : \sprintf('. %s', $migration->obstacle)));
            $this->said[$migration->id->value] = $migration->state->value;
        }
    }

    /** A signal ends it early. */
    private function pause(float $seconds): void
    {
        if ($seconds > 0 && !$this->isStopped) {
            usleep((int) ($seconds * 1_000_000));
        }
    }
}
