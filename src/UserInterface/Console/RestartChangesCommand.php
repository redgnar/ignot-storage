<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Objects\RestartChanges;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:changes:restart', 'After the database was brought back from a copy: whoever follows the changes begins again')]
final readonly class RestartChangesCommand
{
    public function __construct(private RestartChanges $restartChanges) {}

    public function __invoke(OutputInterface $output): int
    {
        ($this->restartChanges)();
        $output->writeln('Whoever follows the changes of a type is told to begin again.');

        return Command::SUCCESS;
    }
}
