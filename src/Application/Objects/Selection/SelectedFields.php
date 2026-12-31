<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use Ingot\JsonPointer;

/** @implements \IteratorAggregate<array-key, SelectedField> */
final readonly class SelectedFields implements \IteratorAggregate
{
    /** @var array<SelectedField> */
    private array $fields;

    public function __construct(SelectedField ...$fields)
    {
        $this->fields = $fields;
    }

    public static function all(Fields $fields): self
    {
        return new self(...array_map(static fn(Field $field): SelectedField => new SelectedField($field), iterator_to_array($fields)));
    }

    public function areNone(): bool
    {
        return $this->fields === [];
    }

    /** What to show of the object a reference points at, null when it stays an id. */
    public function openedAt(JsonPointer $at): ?Selection
    {
        return $this->at($at)?->opened;
    }

    /** What to show of the file that is named there, null when it stays an id. */
    public function factsAt(JsonPointer $at): ?SelectedFacts
    {
        return $this->at($at)?->facts;
    }

    /** Whether something of a file is shown. */
    public function haveFacts(): bool
    {
        return array_any($this->fields, static fn(SelectedField $selected): bool => $selected->facts !== null || $selected->inside?->haveFacts() === true);
    }

    public function openAny(): bool
    {
        return array_any($this->fields, static fn(SelectedField $selected): bool => $selected->opened !== null || $selected->inside?->openAny() === true);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }

    private function at(JsonPointer $at): ?SelectedField
    {
        // No name begins with a digit, and every place in a list does.
        $names = array_values(array_filter($at->segments, static fn(string $segment): bool => !ctype_digit($segment)));
        $selected = $this->named($names[0]);

        return isset($names[1]) ? $selected?->inside?->named($names[1]) : $selected;
    }

    private function named(string $name): ?SelectedField
    {
        return array_find($this->fields, static fn(SelectedField $selected): bool => $selected->field->name->value === $name);
    }
}
