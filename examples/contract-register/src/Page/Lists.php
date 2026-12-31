<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectPage;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;

/** The lists that are on more than one page, with what whoever reads can ask for. */
final readonly class Lists
{
    public function __construct(private StoreReader $store, private ShownTypes $shown) {}

    public function contracts(Filter $filter, string $sort, string $cursor, int $limit = 50): ObjectPage
    {
        return $this->store->page(ObjectType::Contract, 'number,status,starts_on,ends_on,yearly_value,unit{name},category{name},' . $this->counterparty(), $filter, $sort, $cursor, $limit);
    }

    /** @return ObjectPage|null null when issues are not shown */
    public function issues(Filter $filter): ?ObjectPage
    {
        return $this->shown->of(ObjectType::Issue)->isThere()
            ? $this->store->page(ObjectType::Issue, \sprintf('number,status,happened_on,amount_claimed,amount_settled,contract{number},handler{%s}', $this->employee()), $filter, '-happened_on')
            : null;
    }

    public function counterparty(string $field = 'counterparty'): string
    {
        return \sprintf('%s{%s}', $field, $this->shown->of(ObjectType::Counterparty)->select('name', 'first_name', 'kind'));
    }

    public function employee(): string
    {
        return $this->shown->of(ObjectType::Employee)->select('first_name', 'last_name', 'email', 'role');
    }
}
