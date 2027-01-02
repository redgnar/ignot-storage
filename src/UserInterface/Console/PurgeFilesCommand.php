<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Files\PurgedFile;
use App\Application\Files\PurgeFiles;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

/** It says nothing when there was nothing to do, because it is run every few minutes. */
#[AsCommand('app:files:purge', 'Removes the bytes of files that were removed, and files no object has named within ' . PurgeFiles::TIME_TO_NAME)]
final readonly class PurgeFilesCommand
{
    /** Lazy, so that a storage that cannot be used is a run that failed, and not a command that cannot be made. */
    public function __construct(#[Lazy] private PurgeFiles $purgeFiles) {}

    public function __invoke(OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $removed = $failed = 0;

        foreach (($this->purgeFiles)() as $purged) {
            if ($purged->failure === null) {
                ++$removed;

                if ($purged->isAbandoned()) {
                    $output->writeln('No object has named ' . self::describe($purged));
                }
            } else {
                ++$failed;
                $errors->writeln(\sprintf('Not removed: %s/%s: %s', $purged->type->value, $purged->file->id->value, self::reasonOf($purged->failure)), OutputInterface::OUTPUT_RAW);
            }
        }

        if ($removed > 0) {
            $output->writeln(\sprintf('Files removed: %d', $removed));
        }

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** The first message says only that it failed. */
    private static function reasonOf(\RuntimeException $failure): string
    {
        return $failure->getMessage() . ($failure->getPrevious() === null ? '' : ' ' . $failure->getPrevious()->getMessage());
    }

    private static function describe(PurgedFile $purged): string
    {
        return FileLine::of($purged->type->value . '/' . $purged->file->id->value, $purged->file);
    }
}
