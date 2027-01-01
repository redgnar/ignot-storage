<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Register\ContractShape;
use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\Caller;
use ContractRegister\Store\Created;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('register:generate', 'Fill the store with a made-up register. Can be repeated, and changes nothing that is already there')]
final readonly class GenerateCommand
{
    public function __construct(private StoreClient $store, private ShownTypes $shown) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('How many counterparties')]
        int $counterparties = 2000,
        #[Option('Another one gives another register')]
        int $seed = 1,
    ): int {
        $caller = new Caller('register/generator');
        $created = new Created();
        $contract = ContractShape::of($this->shown->of(ObjectType::Contract));

        foreach (new GeneratedRegister($counterparties, $seed)->batches() as $batch) {
            $created = $created->plus($this->store->create($batch->fitting($contract), $caller));
        }

        $io->success(\sprintf('%d objects are new, %d were left as they are.', $created->new, $created->left));

        return 0;
    }
}
