<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Page\Writer;
use ContractRegister\Store\Change;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;

/** What an object is called on a page. */
final readonly class Names
{
    public function __construct(private StoreReader $store, private ShownTypes $shown) {}

    /**
     * @param array<string> $ids
     *
     * @return array<string, string> by the ids, without those that are gone or have no name that is shown
     */
    public function of(ObjectType $type, array $ids): array
    {
        $select = $ids === [] ? '' : $this->shown->of($type)->select(...match ($type) {
            ObjectType::Counterparty => ['name', 'first_name'],
            ObjectType::Employee => ['last_name', 'first_name'],
            ObjectType::CounterpartyAddress => ['kind', 'street', 'city'],
            ObjectType::Contract, ObjectType::Issue => ['number'],
            ObjectType::Unit, ObjectType::ContractCategory => ['name'],
            ObjectType::LeaseTerms => ['premises'],
            ObjectType::SupplyTerms => ['goods'],
        });

        return $select === '' ? [] : array_map(static fn(StoredObject $one): string => self::name($type, $one->content), $this->store->some($type, $ids, $select));
    }

    /** @return array<string, string> by the identities the store keeps */
    public function ofWriters(Change ...$changes): array
    {
        $ids = [];

        foreach ($changes as $change) {
            $ids[$change->by] = Writer::idIn($change->by);
        }

        $names = $this->of(ObjectType::Employee, $ids);

        return array_map(static fn(string $id): string => $names[$id] ?? $id, $ids);
    }

    /** @param array<string, mixed> $content */
    public static function name(ObjectType $type, array $content): string
    {
        $text = static fn(string $field): string => \is_string($content[$field] ?? null) ? $content[$field] : '';

        return match ($type) {
            ObjectType::Counterparty => $text('name') === '' ? 'a counterparty' : trim($text('first_name') . ' ' . $text('name')),
            ObjectType::Employee => trim($text('first_name') . ' ' . $text('last_name')),
            ObjectType::CounterpartyAddress => \sprintf('%s: %s, %s', $text('kind'), $text('street'), $text('city')),
            ObjectType::Contract => $text('number') === '' ? 'Contract without a number' : 'Contract ' . $text('number'),
            ObjectType::Issue => 'Issue ' . $text('number'),
            ObjectType::Unit, ObjectType::ContractCategory => $text('name'),
            ObjectType::LeaseTerms => 'Terms of the lease: ' . $text('premises'),
            ObjectType::SupplyTerms => 'Terms of the supply: ' . $text('goods'),
        };
    }
}
