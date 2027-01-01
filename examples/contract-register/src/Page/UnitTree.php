<?php

declare(strict_types=1);

namespace ContractRegister\Page;

use ContractRegister\Store\ObjectType;
use ContractRegister\Store\StoredObject;
use ContractRegister\Store\StoreReader;

/** The units to choose from, each below the one it belongs to. */
final readonly class UnitTree
{
    public function __construct(private StoreReader $store) {}

    /** @return array<string, string> the names by the ids, with a dash for each level */
    public function choices(): array
    {
        $below = [];
        $cursor = '';

        do {
            $page = $this->store->page(ObjectType::Unit, 'name,parent', sort: 'name', cursor: $cursor, limit: 100);

            foreach ($page->objects as $unit) {
                $below[$unit->text('parent')][] = $unit;
            }

            $cursor = $page->next ?? '';
        } while ($cursor !== '');

        return self::named($below, '', 0);
    }

    /**
     * @param array<string, string> $choices
     *
     * @return array<string, string> without the dashes
     */
    public static function names(array $choices): array
    {
        return array_map(static fn(string $name): string => preg_replace('/^(– )+/u', '', $name) ?? $name, $choices);
    }

    /**
     * @param array<string, list<StoredObject>> $below by the id of the unit above
     *
     * @return array<string, string>
     */
    private static function named(array $below, string $above, int $level): array
    {
        $names = [];

        foreach ($below[$above] ?? [] as $unit) {
            $names[$unit->id] = str_repeat('– ', $level) . $unit->text('name');
            $names += self::named($below, $unit->id, $level + 1);
        }

        return $names;
    }
}
