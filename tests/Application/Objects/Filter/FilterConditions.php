<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Filter;

/** What every condition should find, for the databases and for the fake alike. */
final class FilterConditions
{
    /** The same places in a list of structures and in one of simple values, which holds no empty entry. */
    public const array LISTS = [
        ['name' => 'n', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'integer', 'filterable' => true]],
        ['name' => 'items', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [
            ['name' => 'name', 'kind' => 'text', 'classification' => 'public', 'description' => 'A field.'],
            ['name' => 'quantity', 'kind' => 'integer', 'filterable' => true, 'classification' => 'public', 'description' => 'A field.'],
        ]]],
    ];

    /**
     * Every condition there is, with what it says about the place of a value: 1, 2, 3, or null for none.
     *
     * @return array<string, \Closure(?int): bool>
     */
    public static function of(string $field, string $low, string $middle, string $high): array
    {
        $third = $middle === $high ? 2 : 3;

        return [
            "$field == $middle" => static fn(?int $place): bool => $place === 2,
            "$field != $middle" => static fn(?int $place): bool => $place !== 2,
            "$field < $middle" => static fn(?int $place): bool => $place !== null && $place < 2,
            "$field <= $middle" => static fn(?int $place): bool => $place !== null && $place <= 2,
            "$field > $middle" => static fn(?int $place): bool => $place !== null && $place > 2,
            "$field >= $middle" => static fn(?int $place): bool => $place !== null && $place >= 2,
            "$field in [$middle]" => static fn(?int $place): bool => $place === 2,
            "$field in [$low, $high]" => static fn(?int $place): bool => $place === 1 || $place === $third,
            "$field not in [$middle]" => static fn(?int $place): bool => $place !== 2,
            "$field not in [$low, $high]" => static fn(?int $place): bool => $place !== 1 && $place !== $third,
            "$field == null" => static fn(?int $place): bool => $place === null,
            "$field != null" => static fn(?int $place): bool => $place !== null,
        ];
    }

    /** @return array<int, list<int|null>> the values in the lists of each object */
    public static function entries(): array
    {
        return [1 => [], [1], [2], [3], [1, 3], [2, 2], [3, 1, 2], [null], [null, 2], [1, null]];
    }

    /** @param list<int|null> $places */
    public static function document(array $places): string
    {
        return json_encode([
            'n' => \count($places),
            'tags' => array_values(array_filter($places, \is_int(...))),
            'items' => array_map(static fn(?int $place): array => ['name' => 'x', 'quantity' => $place], $places),
        ], \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, list<int>> the objects each condition finds */
    public static function onLists(): array
    {
        $found = [];

        foreach (['tags', 'items.quantity'] as $field) {
            foreach (self::of($field, '1', '2', '3') as $condition => $holds) {
                // Those that hold without a value say that no entry meets the opposite.
                $found[$condition] = array_keys(array_filter(
                    self::entries(),
                    static fn(array $places): bool => $holds(null) ? array_all($places, static fn(?int $place): bool => $holds($place)) : array_any($places, static fn(?int $place): bool => $holds($place)),
                ));
                $found["not ($condition)"] = array_values(array_diff(array_keys(self::entries()), $found[$condition]));
            }
        }

        return $found;
    }
}
