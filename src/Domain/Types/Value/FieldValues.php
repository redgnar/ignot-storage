<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\Fields;

/** The values of the fields that have one. */
final readonly class FieldValues
{
    /** @var array<string, FieldValue> in the order of the fields */
    private array $values;

    /** @param Fields|null $fields null for none, which have no value either */
    public function __construct(?Fields $fields, NamedValue ...$values)
    {
        $given = [];

        foreach ($values as $value) {
            $given[$value->name->value] = $value->value;
        }

        $ordered = [];

        foreach ($fields ?? [] as $field) {
            $name = $field->name->value;

            if (isset($given[$name])) {
                $ordered[$name] = $given[$name];
            } elseif ($field->required) {
                throw new ValueNotValid(\sprintf('The field "%s" has to have a value.', $name));
            }
        }

        if (\count($ordered) !== \count($values)) {
            throw new ValueNotValid('A value has a field of its own.');
        }

        $this->values = $ordered;
    }

    public function of(FieldName $field): ?FieldValue
    {
        return $this->values[$field->value] ?? null;
    }

    public function areNone(): bool
    {
        return $this->values === [];
    }

    public function size(): int
    {
        return array_sum(array_map(static fn(FieldValue $value): int => $value->size(), $this->values));
    }

    /** @param self|null $before null when there was nothing */
    public function changedSince(?self $before): FieldNames
    {
        $then = $before === null ? [] : $before->values;
        $changed = [];

        foreach ($this->values + $then as $name => $value) {
            $now = $this->values[$name] ?? null;

            if ($now === null || !isset($then[$name]) || !$now->equals($then[$name])) {
                $changed[] = new FieldName($name);
            }
        }

        return new FieldNames(...$changed);
    }

    /** Fields without a value are left out. */
    public function toJson(): \stdClass
    {
        return (object) array_map(static fn(FieldValue $value): mixed => $value->toJson(), $this->values);
    }
}
