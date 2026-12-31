<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Access\RemoveEndedTokens;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** It says nothing when there was nothing to do. */
#[AsCommand('app:access-tokens:purge', 'Removes the access tokens that have ended')]
final readonly class PurgeAccessTokensCommand
{
    public function __construct(private RemoveEndedTokens $removeEndedTokens) {}

    public function __invoke(OutputInterface $output): int
    {
        $removed = ($this->removeEndedTokens)();

        if ($removed > 0) {
            $output->writeln(\sprintf('Access tokens removed: %d', $removed));
        }

        return Command::SUCCESS;
    }
}
