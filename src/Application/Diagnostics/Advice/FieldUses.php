<?php

declare(strict_types=1);

namespace App\Application\Diagnostics\Advice;

use App\Application\Diagnostics\Shape\AnyShape;
use App\Application\Diagnostics\Shape\ConditionShape;
use App\Application\Diagnostics\Shape\EntryShape;
use App\Application\Diagnostics\Shape\EveryShape;
use App\Application\Diagnostics\Shape\FieldShape;
use App\Application\Diagnostics\Shape\ListShape;

/** The fields a list names anywhere, and compares or sorts by. */
final class FieldUses
{
    /** @return list<FieldShape> with the condition of the profile, and without the order */
    public static function compared(ListShape $shape): array
    {
        return [...self::in($shape->filter), ...self::in($shape->profile)];
    }

    /** @return list<string> their paths */
    public static function of(ListShape $shape): array
    {
        // A search needs the field to be searchable, and no index of it.
        $compared = array_filter(self::compared($shape), static fn(FieldShape $one): bool => !$one->kind->isSearch());
        $paths = array_map(static fn(FieldShape $one): string => $one->field->value, array_values($compared));

        return array_values(array_unique($shape->sort === null ? $paths : [...$paths, $shape->sort->value]));
    }

    /** @return list<string> the paths of those it searches */
    public static function searched(ListShape $shape): array
    {
        return array_values(array_map(static fn(FieldShape $one): string => $one->field->value, array_filter(self::compared($shape), static fn(FieldShape $one): bool => $one->kind->isSearch())));
    }

    /** @return list<FieldShape> */
    public static function in(?ConditionShape $shape): array
    {
        return match (true) {
            $shape instanceof FieldShape => [$shape],
            $shape instanceof EntryShape => self::in($shape->condition),
            $shape instanceof EveryShape, $shape instanceof AnyShape => array_merge(...array_map(self::in(...), $shape->conditions)),
            default => [],
        };
    }
}
