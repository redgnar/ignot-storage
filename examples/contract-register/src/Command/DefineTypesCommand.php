<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Register\TypeChange;
use ContractRegister\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('register:types', 'Define the types of the register in the store. Can be repeated')]
final readonly class DefineTypesCommand
{
    public function __construct(
        private StoreClient $store,
        private string $typesDirectory,
        private string $changesDirectory,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        // A type has to be there before another one points at it, hence the numbers in the names of the files.
        $files = glob($this->typesDirectory . '/*.json');

        if ($files === false || $files === []) {
            throw new \LogicException('No types in ' . $this->typesDirectory);
        }

        foreach ($files as $file) {
            $definition = (string) file_get_contents($file);

            if (!$this->store->isDefinedAs($definition) && !$this->isChanged($file)) {
                $this->store->define($definition);
            }
        }

        $io->success(\sprintf('%d types are defined.', \count($files)));

        return 0;
    }

    /** One that has had its changes stays as it is. */
    private function isChanged(string $file): bool
    {
        return array_any(
            TypeChange::all($this->changesDirectory),
            fn(TypeChange $change): bool => str_ends_with($file, '-' . $change->type . '.json') && $this->store->isDefinedAs($change->definition),
        );
    }
}
