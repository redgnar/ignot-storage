<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Store\Finding;
use ContractRegister\Store\ObjectType;

/** What is checked here before the store is asked to hold a content, typed or of an earlier revision. */
final readonly class Rules
{
    public function __construct(private ContractRules $contracts) {}

    /** @return list<Finding> */
    public function findings(ObjectType $type, string $id, FormValues $values): array
    {
        return match ($type) {
            ObjectType::Counterparty => CounterpartyRules::findings($values),
            ObjectType::Contract => $this->contracts->findings($id, $values),
            default => [],
        };
    }
}
