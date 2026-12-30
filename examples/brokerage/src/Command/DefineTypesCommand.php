<?php

declare(strict_types=1);

namespace Brokerage\Command;

use Brokerage\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('office:types', 'Define the types of the office in the store. Can be repeated')]
final readonly class DefineTypesCommand
{
    public function __construct(
        private StoreClient $store,
        private string $typesDirectory,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        // A type has to be there before another one points at it, hence the numbers in the names of the files.
        $files = glob($this->typesDirectory . '/*.json');

        if ($files === false || $files === []) {
            throw new \LogicException('No types in ' . $this->typesDirectory);
        }

        foreach ($files as $file) {
            $this->store->define((string) file_get_contents($file));
        }

        $io->success(\sprintf('%d types are defined.', \count($files)));

        return 0;
    }
}
