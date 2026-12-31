<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Types\RefreshStatistics;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:tables:refresh', 'Renews the statistics by which the database chooses an index, and changes no data')]
final readonly class RefreshTablesCommand
{
    public function __construct(private RefreshStatistics $refreshStatistics) {}

    public function __invoke(OutputInterface $output): int
    {
        foreach (($this->refreshStatistics)() as $type) {
            $output->writeln(\sprintf('%s: %.1f s', $type->name->value, $type->seconds));
        }

        return Command::SUCCESS;
    }
}
