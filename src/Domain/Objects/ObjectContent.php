<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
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

    /** @param self|null $before null for content that is the first one */
    public function fieldsChangedSince(?self $before): FieldNames
    {
        $now = $this->written();
        $then = $before?->written() ?? [];
        $names = array_filter(array_keys($now + $then), static fn(string $name): bool => ($now[$name] ?? null) !== ($then[$name] ?? null));

        return new FieldNames(...array_map(static fn(string $name): FieldName => new FieldName($name), $names));
    }

    /** A document that is read back as the same content. Fields without a value are left out. */
    public function toJson(): string
    {
        return json_encode(
            (object) array_map(static fn(FieldValue $value): string|int|float|bool => $value->toJson(), $this->values),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_UNESCAPED_SLASHES,
        );
    }

    /** @return array<string, string|int|bool> */
    private function written(): array
    {
        return array_map(static fn(FieldValue $value): string|int|bool => $value->value, $this->values);
    }
}
