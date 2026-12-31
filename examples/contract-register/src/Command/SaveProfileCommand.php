<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Store\StoreAccess;
use ContractRegister\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('register:profile', 'Save the profile the pages read with. Can be repeated')]
final readonly class SaveProfileCommand
{
    public function __construct(
        private StoreClient $store,
        private string $profilesDirectory,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        $this->store->saveProfile(StoreAccess::PROFILE, (string) file_get_contents(\sprintf('%s/%s.json', $this->profilesDirectory, StoreAccess::PROFILE)));
        $io->success('The profile is saved.');

        return 0;
    }
}
