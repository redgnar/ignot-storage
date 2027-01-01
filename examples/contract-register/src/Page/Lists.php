<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Register\ContractShape;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectPage;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoreReader;
use ContractRegister\Store\StoreRefused;

/** The lists that are on more than one page, with what whoever reads can ask for. */
final readonly class Lists
{
    public function __construct(private StoreReader $store, private ShownTypes $shown) {}

    public function contracts(Filter $filter, string $sort, string $cursor, int $limit = 50): ObjectPage
    {
        $select = \sprintf('number,status,starts_on,%s,yearly_value,unit{name},category{name},%s', $this->contract()->field('ends_on'), $this->counterparty());

        try {
            return $this->store->page(ObjectType::Contract, $select, $filter, $sort, $cursor, $limit);
        } catch (StoreRefused $refusal) {
            // The order of a field does not go on across a change of the type.
            return $refusal->isAbout('cursor') ? $this->store->page(ObjectType::Contract, $select, $filter, $sort, limit: $limit)->fromTheBeginning() : throw $refusal;
        }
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

    public function contract(): ContractShape
    {
        return ContractShape::of($this->shown->of(ObjectType::Contract));
    }
}
