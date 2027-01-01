<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ReferrerReader;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\TypeName;

/** The fields that point at each type, asked for once in a transaction, in which they cannot change. */
final class HeldFields
{
    /** @var array<string, PointingFields> by the type they point at */
    private array $fields = [];

    public function __construct(private readonly ReferrerReader $referrers) {}

    /** @return list<PointingField> */
    public function of(TypeName $target, OnDelete $rule): array
    {
        $fields = $this->fields[$target->value] ??= $this->referrers->heldFields($target);

        return array_values(array_filter(iterator_to_array($fields), static fn(PointingField $field): bool => $field->onDelete === $rule));
    }
}
