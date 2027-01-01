<?php

declare(strict_types=1);

namespace ContractRegister\Command;

use ContractRegister\Register\ContractShape;
use ContractRegister\Register\GeneratedRegister;
use ContractRegister\Store\Caller;
use ContractRegister\Store\Filled;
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
        #[Option('How many contracts the first counterparty has besides their own few')]
        int $largest = 0,
        #[Option('Leave out so many counterparties, which are there already')]
        int $from = 0,
    ): int {
        $caller = new Caller('register/generator');
        $filled = new Filled();
        $contract = ContractShape::of($this->shown->of(ObjectType::Contract));

        foreach (new GeneratedRegister($counterparties, $seed, $largest, $from)->batches() as $batch) {
            $filled = $filled->plus($this->store->create($batch->fitting($contract), $caller));
        }

        $io->success(\sprintf('%d objects are there as they were made up, %d were left as they are now.', $filled->there, $filled->left));

        return 0;
    }
}
