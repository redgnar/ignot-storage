<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\ObjectType;

/** What can be changed here, by the first part of the address. */
enum Section: string
{
    case Counterparties = 'counterparties';
    case Contracts = 'contracts';

    public const string PATTERN = 'counterparties|contracts';

    /** Its value is the route of the card as well. */
    public function type(): ObjectType
    {
        return match ($this) {
            self::Counterparties => ObjectType::Counterparty,
            self::Contracts => ObjectType::Contract,
        };
    }
}
