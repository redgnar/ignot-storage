<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Diagnostics\DiagnoseStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:diagnose', 'Says what does not work, which lists are slow and what to do about it, and changes nothing')]
final readonly class DiagnoseCommand
{
    public function __construct(private DiagnoseStore $diagnose) {}

    public function __invoke(SymfonyStyle $io, #[Option('"text", or "json" for a program')] string $format = 'text'): int
    {
        if (!\in_array($format, ['text', 'json'], true)) {
            $io->getErrorStyle()->writeln('The format is "text" or "json".');

            return Command::INVALID;
        }

        $diagnosis = ($this->diagnose)();
        $io->writeln($format === 'json' ? DiagnosisJson::of($diagnosis) : DiagnosisText::of($diagnosis), OutputInterface::OUTPUT_RAW);

        return $diagnosis->works() ? Command::SUCCESS : Command::FAILURE;
    }
}
