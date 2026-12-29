<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Value\FieldValue;

/** The values of the fields that have one. */
final readonly class ObjectContent
{
    /** @var array<string, FieldValue> in the order of the fields */
    private array $values;

    public function __construct(Fields $fields, NamedValue ...$values)
    {
        $given = [];

        foreach ($values as $value) {
            $given[$value->name->value] = $value->value;
        }

        $ordered = [];

        foreach ($fields as $field) {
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

    public function valueOf(FieldName $field): ?FieldValue
    {
        return $this->values[$field->value] ?? null;
    }

    public function equals(self $other): bool
    {
        return $this->written() === $other->written();
    }

    /** @return array<string, string|int|bool> */
    private function written(): array
    {
        return array_map(static fn(FieldValue $value): string|int|bool => $value->value, $this->values);
    }
}
