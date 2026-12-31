<?php

declare(strict_types=1);

namespace ContractRegister\Form;

use ContractRegister\Page\UnitTree;
use ContractRegister\Store\Filter;
use ContractRegister\Store\ObjectType;
use ContractRegister\Store\ShownTypes;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;

/** What the references of a counterparty or a contract can be chosen from, and the names of those that are chosen. */
final readonly class Choices
{
    public function __construct(private StoreReader $store, private ShownTypes $shown, private UnitTree $units, private Names $names) {}

    /** @return array{units: array<string, string>, employees: array<string, string>, categories: array<string, string>, counterparties: array<string, string>} */
    public function of(ObjectType $type, FormValues ...$contents): array
    {
        $contacts = $counterparties = [];

        foreach ($contents as $content) {
            $contacts[] = $content->text('contact');
            $counterparties[] = $content->text('counterparty');

            foreach ($content->part('relations') as $relation) {
                $counterparties[] = \is_array($relation) && \is_string($relation['other'] ?? null) ? $relation['other'] : '';
            }
        }

        $employees = $type === ObjectType::Counterparty && $this->shown->of(ObjectType::Employee)->has('last_name') ? $this->employees() : [];

        return [
            'units' => $this->units->choices(),
            'employees' => $employees + $this->names->of(ObjectType::Employee, array_diff($contacts, array_keys($employees))),
            'categories' => $type === ObjectType::Contract ? $this->all(ObjectType::ContractCategory, 'name', new Filter(), 'name', static fn(StoredObject $one): string => $one->text('name')) : [],
            'counterparties' => $this->names->of(ObjectType::Counterparty, $counterparties),
        ];
    }

    /**
     * @param array{units: array<string, string>, employees: array<string, string>, categories: array<string, string>, counterparties: array<string, string>} $choices
     *
     * @return array<string, string> all of them by their ids, the units without the dashes of their level
     */
    public static function names(array $choices): array
    {
        $choices['units'] = array_map(static fn(string $name): string => preg_replace('/^(– )+/u', '', $name) ?? $name, $choices['units']);

        return array_merge(...array_values($choices));
    }

    /** @return array<string, string> those who still work here, with their units, because names repeat */
    public function employees(): array
    {
        return $this->all(ObjectType::Employee, 'last_name,first_name,unit{name}', new Filter('active'), 'last_name', static function (StoredObject $one): string {
            $unit = $one->content['unit'] ?? null;

            return \sprintf('%s %s, %s', $one->text('last_name'), $one->text('first_name'), \is_array($unit) && \is_string($unit['name'] ?? null) ? $unit['name'] : '');
        });
    }

    /**
     * @param \Closure(StoredObject): string $name
     *
     * @return array<string, string>
     */
    private function all(ObjectType $type, string $select, Filter $filter, string $sort, \Closure $name): array
    {
        $names = [];
        $cursor = '';

        do {
            $page = $this->store->page($type, $select, $filter, $sort, $cursor, 100);

            foreach ($page->objects as $one) {
                $names[$one->id] = $name($one);
            }

            $cursor = $page->next ?? '';
        } while ($cursor !== '');

        return $names;
    }
}
