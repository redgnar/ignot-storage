<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

final readonly class TypeLinks
{
    /** @var array<string, TypeNames> what each type points at */
    private array $targets;

    public function __construct(TypeLink ...$links)
    {
        $targets = [];

        foreach ($links as $link) {
            $targets[$link->from->value][] = $link->to;
        }

        ksort($targets, \SORT_STRING);
        $this->targets = array_map(static fn(array $names): TypeNames => new TypeNames(...$names), $targets);
    }

    /**
     * Each type before those it points at, and where they point at each other, whatever is asked for, in the same order.
     *
     * @return list<TypeName>
     */
    public function referringFirst(TypeNames $types): array
    {
        $left = [];

        foreach (array_keys($this->targets) as $name) {
            $this->leave(new TypeName($name), $left);
        }

        // Those without any link are related to nothing, so their place among the others does not matter.
        $places = array_flip(array_reverse(array_keys(array_filter($left))));
        $names = iterator_to_array($types, false);
        usort($names, static fn(TypeName $one, TypeName $other): int => [$places[$one->value] ?? \PHP_INT_MAX, $one->value] <=> [$places[$other->value] ?? \PHP_INT_MAX, $other->value]);

        return $names;
    }

    /** @param array<string, bool> $left the types all of whose targets are in it before them; false while they are looked for */
    private function leave(TypeName $type, array &$left): void
    {
        if (isset($left[$type->value])) {
            return;
        }

        $left[$type->value] = false;

        foreach ($this->targets[$type->value] ?? [] as $target) {
            $this->leave($target, $left);
        }

        unset($left[$type->value]);
        $left[$type->value] = true;
    }
}
