<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\FieldPath;

/** Which field of the former definition each field of the new one was. Without a word it is the one of the same name in the same place. */
final readonly class FieldOrigins
{
    /** @var array<string, PlacedField> by the new paths */
    private array $origins;

    public function __construct(PlacedFields $former, PlacedFields $new, FieldRename ...$renames)
    {
        $from = $gone = [];

        foreach ($renames as $rename) {
            $from[$rename->to->value] = $rename->from;
            $gone[$rename->from->value] = $rename;
        }

        $origins = [];

        foreach ($new as $path => $field) {
            $part = $field->part === null ? null : $origins[$field->part->path->value] ?? null;
            $part = $part?->hasFields() === true ? $part : null;
            $same = $field->part === null ? $path : ($part === null ? '' : $part->path->value . '.' . $field->field->name->value);
            $origin = isset($from[$path]) ? $former->at($from[$path]) : ($same === '' || isset($gone[$same]) ? null : $former->at(new FieldPath($same)));

            if ($origin !== null) {
                $origins[$path] = $origin;
            }
        }

        $this->origins = $origins;
    }

    /** @return PlacedField|null null for a field that is new */
    public function of(FieldPath $path): ?PlacedField
    {
        return $this->origins[$path->value] ?? null;
    }

    /** @param FieldPath $former of a field of the former definition */
    public function keep(FieldPath $former): bool
    {
        return array_any($this->origins, static fn(PlacedField $origin): bool => $origin->path->value === $former->value);
    }
}
