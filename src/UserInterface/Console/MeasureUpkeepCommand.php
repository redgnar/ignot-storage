<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\NoteRun;
use App\Application\Diagnostics\StoreCommand;
use App\Application\Metrics\MeasureUpkeep;
use App\Application\Migrations\Port\FailureText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:metrics:upkeep', 'Measures migrations and the files that wait to be removed. RoadRunner runs it beside its workers')]
final class MeasureUpkeepCommand implements SignalableCommandInterface
{
    private bool $isStopped = false;

    public function __construct(private readonly MeasureUpkeep $measureUpkeep, private readonly FailureText $failureText, private readonly NoteRun $noteRun) {}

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
        #[Option('Goes on running, and measures again after so many seconds')]
        int $every = 0,
    ): int {
        if ($every < 0) {
            $io->getErrorStyle()->writeln('The number of seconds is not negative.');

            return Command::INVALID;
        }

        do {
            $hasFailed = $this->measure($io);
            $this->noteRun->whileRunning(StoreCommand::MeasureUpkeep, $hasFailed);

            if ($every > 0 && !$this->isStopped) {
                // A signal ends it early.
                sleep($every);
            }
        } while ($every > 0 && !$this->isStopped);

        return $hasFailed ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return bool whether it broke off */
    private function measure(SymfonyStyle $io): bool
    {
        try {
            ($this->measureUpkeep)();
        } catch (\Exception $failure) {
            $io->getErrorStyle()->writeln(\sprintf('The upkeep was not measured: %s', $this->failureText->of($failure)));

            return true;
        }

        return false;
    }
}
