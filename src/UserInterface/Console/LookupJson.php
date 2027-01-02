<?php

declare(strict_types=1);

namespace App\UserInterface\Console;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeName;

/** Lookups as the store takes them. */
final class LookupJson
{
    /** @return array<string, string|list<string>> */
    public static function one(Lookup $lookup): array
    {
        $equal = array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->equal, false));

        return ['equal' => $equal] + ($lookup->sort === null ? [] : ['sort' => $lookup->sort->value]);
    }

    /** @return array{lookups: list<array<string, string|list<string>>>} */
    public static function all(Lookups $lookups): array
    {
        return ['lookups' => array_map(self::one(...), iterator_to_array($lookups, false))];
    }

    public static function path(TypeName $type): string
    {
        return \sprintf('/types/%s/lookups', $type->value);
    }
}
