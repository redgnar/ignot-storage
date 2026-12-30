<?php

declare(strict_types=1);

namespace Brokerage\Command;

use Brokerage\Office\GeneratedOffice;
use Brokerage\Store\Caller;
use Brokerage\Store\Created;
use Brokerage\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('office:generate', 'Fill the store with a made-up office. Can be repeated, and changes nothing that is already there')]
final readonly class GenerateCommand
{
    public function __construct(private StoreClient $store) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('How many customers')]
        int $customers = 2000,
        #[Option('Another one gives another office')]
        int $seed = 1,
    ): int {
        $caller = new Caller('office/generator');
        $created = new Created();

        foreach (new GeneratedOffice($customers, $seed)->batches() as $batch) {
            $created = $created->plus($this->store->create($batch, $caller));
        }

        $io->success(\sprintf('%d objects are new, %d were left as they are.', $created->new, $created->left));

        return 0;
    }
}
