<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Objects\LocatedField;
use App\Application\Types\TypeNames;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\TypeName;

/** New types none of which can be defined as a whole before the others. */
final readonly class TypeCircle
{
    /** @param non-empty-list<WantedType> $types */
    private function __construct(public array $types) {}

    /** @param non-empty-list<WantedType> $waiting each points at another of them */
    public static function among(array $waiting): self
    {
        $byName = [];

        foreach ($waiting as $one) {
            $byName[$one->definition->name->value] = $one;
        }

        $reached = array_map(static fn(WantedType $one): array => self::reachedFrom($one, $byName), $byName);
        // Another circle may have to be there before this one, and that one waits for nothing but itself.
        $first = array_find_key($reached, static fn(array $names, string $from): bool => array_all($names, static fn(bool $_, string $name): bool => isset($reached[$name][$from])));
        $circle = $first === null ? [] : array_values(array_intersect_key($byName, $reached[$first]));

        return new self($circle === [] ? $waiting : $circle);
    }

    public function names(): TypeNames
    {
        return new TypeNames(...array_map(static fn(WantedType $one): TypeName => $one->definition->name, $this->types));
    }

    /**
     * @param array<string, WantedType> $waiting
     *
     * @return array<string, bool> by their names
     */
    private static function reachedFrom(WantedType $one, array $waiting): array
    {
        $reached = [];
        $ahead = [$one];

        while ($ahead !== []) {
            $next = array_pop($ahead);

            foreach (LocatedField::all($next->definition->fields) as $located) {
                $to = $located->field instanceof ReferenceField ? $located->field->to->value : '';

                if (isset($waiting[$to]) && !isset($reached[$to]) && $to !== $next->definition->name->value) {
                    $reached[$to] = true;
                    $ahead[] = $waiting[$to];
                }
            }
        }

        return $reached;
    }
}
