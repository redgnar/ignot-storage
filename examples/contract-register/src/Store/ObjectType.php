<?php

declare(strict_types=1);

namespace ContractRegister\Store;

enum ObjectType: string
{
    case Unit = 'unit';
    case Employee = 'employee';
    case ContractCategory = 'contract_category';
    case Counterparty = 'counterparty';
    case CounterpartyAddress = 'counterparty_address';
    case Contract = 'contract';
    case LeaseTerms = 'lease_terms';
    case SupplyTerms = 'supply_terms';
    case Issue = 'issue';
}
