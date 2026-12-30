<?php

declare(strict_types=1);

namespace App\Domain\Types\Value;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\MaxItems;

/** A list without any entry is no value. */
final readonly class ListValue extends FieldValue
{
    /** @var list<FieldValue> */
    public array $entries;

    public function __construct(MaxItems $max, FieldValue ...$entries)
    {
        if ($entries === []) {
            throw new ValueNotValid('A list has at least one entry.');
        }

        $max->check(\count($entries));
        $this->entries = array_values($entries);
    }

    public function equals(FieldValue $other): bool
    {
        return $other instanceof self
            && \count($this->entries) === \count($other->entries)
            && array_all($this->entries, static fn(FieldValue $entry, int $index): bool => $entry->equals($other->entries[$index]));
    }

    public function size(): int
    {
        return 1 + array_sum(array_map(static fn(FieldValue $entry): int => $entry->size(), $this->entries));
    }

    /** @return list<mixed> */
    public function toJson(): array
    {
        return array_map(static fn(FieldValue $entry): mixed => $entry->toJson(), $this->entries);
    }
}
