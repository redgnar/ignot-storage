<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Files\CheckFiles;
use App\Application\Files\FileProblem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

#[AsCommand('app:files:check', 'Compares what the database and the storage know about files, and changes nothing')]
final readonly class CheckFilesCommand
{
    /** Lazy, so that a storage that cannot be used is a run that failed, and not a command that cannot be made. */
    public function __construct(#[Lazy] private CheckFiles $checkFiles) {}

    public function __invoke(OutputInterface $output): int
    {
        $counts = [];
        $failed = false;

        foreach (($this->checkFiles)() as $finding) {
            $title = self::title($finding->problem);
            $counts[$title] = ($counts[$title] ?? 0) + 1;
            $failed = $failed || $finding->problem->isFailure();
            $output->writeln($title . ': ' . ($finding->file === null ? OutputFormatter::escape($finding->path) : FileLine::of($finding->path, $finding->file)));
        }

        foreach ($counts as $title => $count) {
            $output->writeln(\sprintf('%s: %d', $title, $count));
        }

        if ($counts === []) {
            $output->writeln('Nothing found.');
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private static function title(FileProblem $problem): string
    {
        return match ($problem) {
            FileProblem::Unclaimed => 'Not named by an object',
            FileProblem::RemovalOverdue => 'Not removed in time',
            FileProblem::BytesMissing => 'Bytes missing in the storage',
            FileProblem::BytesWithoutRow => 'Bytes the database does not know',
        };
    }
}
