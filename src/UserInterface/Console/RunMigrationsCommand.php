<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\NoteRun;
use App\Application\Diagnostics\StoreCommand;
use App\Application\Migrations\MigrationProgress;
use App\Application\Migrations\Port\FailureText;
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
    /** As much as a worker has. */
    private const string MEMORY = '256M';

    private bool $isStopped = false;

    /** @var array<string, string> what was said last, by the ids of the migrations */
    private array $said = [];

    public function __construct(private readonly RunMigrations $runMigrations, private readonly FailureText $failureText, private readonly NoteRun $noteRun, private readonly int $secondsBetweenLooks = 5) {}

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

        $memory = ini_parse_quantity(\ini_get('memory_limit'));

        if ($memory > 0 && $memory < ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY);
        }

        do {
            $hasFailed = $this->run($io, $objectsPerSecond);
            $this->noteRun->whileRunning(StoreCommand::RunMigrations, $hasFailed);
            $this->pause($watch ? $this->secondsBetweenLooks : 0);
        } while ($watch && !$this->isStopped);

        return $hasFailed ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return bool whether a migration broke off */
    private function run(SymfonyStyle $io, int $objectsPerSecond): bool
    {
        $hasFailed = false;
        $since = microtime(true);

        try {
            foreach (($this->runMigrations)() as $progress) {
                $this->say($io, $progress);
                $hasFailed = $hasFailed || $progress->failure !== null;
                $this->noteRun->whileRunning(StoreCommand::RunMigrations, $hasFailed);

                if ($objectsPerSecond > 0) {
                    $this->pause($progress->objects / $objectsPerSecond - microtime(true) + $since);
                }

                if ($this->isStopped) {
                    break;
                }

                $since = microtime(true);
            }
        } catch (\Exception $failure) {
            // The connection can be lost between two migrations too.
            $io->getErrorStyle()->writeln(\sprintf('The run broke off, and the next one goes on: %s', $this->failureText->of($failure)));

            return true;
        }

        return $hasFailed;
    }

    /** Every migration when it reaches another state, and why one broke off. */
    private function say(SymfonyStyle $io, MigrationProgress $progress): void
    {
        $migration = $progress->migration;
        $name = \sprintf('%s %s', $migration->type->value, $migration->id->value);

        if ($progress->failure !== null) {
            $io->getErrorStyle()->writeln(\sprintf('%s broke off and is tried again by the next run: %s', $name, $this->failureText->of($progress->failure)));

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
