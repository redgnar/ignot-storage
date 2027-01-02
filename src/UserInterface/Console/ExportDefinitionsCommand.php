<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Application\Definitions\DefinitionPath;
use App\Application\Definitions\DirectoryPath;
use App\Application\Definitions\Exception\DirectoryNotUsable;
use App\Application\Definitions\Exception\StoreNotReached;
use App\Application\Definitions\Exception\StoreRefused;
use App\Application\Definitions\ExportDefinitions;
use App\Application\Definitions\StoreAddress;
use App\Application\Types\TypeNames;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\TypeName;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('app:definitions:export', 'Writes the types and profiles of a running store into a directory')]
final readonly class ExportDefinitionsCommand
{
    public function __construct(private ExportDefinitions $exportDefinitions) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Where the files are, and new ones are written')]
        string $directory,
        #[Option('The management door of the store, such as https://store.internal. Its key is read from APPLICATION_KEY')]
        string $store = '',
        #[Option('Writes the lookups of the store too, also over those of a file', name: 'with-lookups')]
        bool $withLookups = false,
    ): int {
        try {
            $report = ($this->exportDefinitions)(new StoreAddress($store), new DirectoryPath($directory), $withLookups);
        } catch (ValueNotValid $refusal) {
            $io->getErrorStyle()->writeln($refusal->getMessage());

            return Command::INVALID;
        } catch (DirectoryNotUsable|StoreNotReached|StoreRefused $failure) {
            $io->getErrorStyle()->writeln($failure->getMessage());

            return Command::FAILURE;
        }

        foreach ($report->written as $path) {
            $io->writeln('written: ' . $path->value);
        }

        self::name($io, 'Lookups of the store that were left out (--with-lookups writes them)', $report->withoutLookups);
        self::name($io, 'Files that keep lookups of their own, which the store does not have', $report->ownLookups);
        self::name($io, 'Files that lost their lookups, because these do not go with the fields any more', $report->lostLookups);

        self::name($io, 'Types with a migration that is not over, which is in no file', $report->migrating);

        if (\count($report->unknown) > 0) {
            $io->writeln('Files of what the store does not have, or has not done: ' . implode(', ', array_map(static fn(DefinitionPath $path): string => $path->value, iterator_to_array($report->unknown))));
        }

        $io->writeln(\sprintf('Written: %d, as they were: %d', \count($report->written), $report->same));

        return Command::SUCCESS;
    }

    private static function name(SymfonyStyle $io, string $what, TypeNames $types): void
    {
        $names = array_map(static fn(TypeName $type): string => $type->value, iterator_to_array($types));

        if ($names !== []) {
            $io->writeln($what . ': ' . implode(', ', $names));
        }
    }
}
