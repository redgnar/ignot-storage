<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Page\Lists;
use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoreReader;

/** Says which contract has a number already, as far as whoever reads can see it. */
final readonly class TakenNumber
{
    public function __construct(private StoreReader $store, private Lists $lists) {}

    /**
     * @param list<Finding> $findings of the store
     *
     * @return list<Finding>
     */
    public function named(array $findings): array
    {
        return array_map(fn(Finding $finding): Finding => $finding->taken === null ? $finding : $this->name($finding, $finding->taken), $findings);
    }

    private function name(Finding $finding, string $contract): Finding
    {
        $seen = $this->store->some(ObjectType::Contract, [$contract], $this->lists->counterparty())[$contract] ?? null;
        $counterparty = $seen->content['counterparty'] ?? null;

        /** @var array<string, mixed>|string|null $counterparty */
        $message = \is_array($counterparty) ? \sprintf('The contract with %s has this number already.', Names::name(ObjectType::Counterparty, $counterparty)) : 'Another contract has this number already.';

        return new Finding($finding->pointer, $message, $seen?->id);
    }
}
