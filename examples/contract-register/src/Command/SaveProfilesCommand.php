<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('register:profiles', 'Save the profiles. Can be repeated')]
final readonly class SaveProfilesCommand
{
    public function __construct(
        private StoreClient $store,
        private string $profilesDirectory,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        $files = glob($this->profilesDirectory . '/*.json');

        if ($files === false || $files === []) {
            throw new \LogicException('No profiles in ' . $this->profilesDirectory);
        }

        foreach ($files as $file) {
            $this->store->saveProfile(basename($file, '.json'), (string) file_get_contents($file));
        }

        $io->success(\sprintf('%d profiles are saved.', \count($files)));

        return 0;
    }
}
