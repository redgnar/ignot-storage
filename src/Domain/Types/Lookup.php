<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldNames;
use App\Domain\Types\Field\FieldPath;

/** A list that has to stay fast: some fields with one value each, in the order of another or of the ids. */
final readonly class Lookup
{
    public function __construct(public ComparedFields $equal, public ?FieldName $sort = null)
    {
        $names = $this->names();

        if ($names !== array_unique($names)) {
            throw new ValueNotValid('A lookup has a field once.');
        }

        if (\count($names) === 1) {
            throw new ValueNotValid('A lookup needs two fields: one alone is fast already.');
        }
    }

    /** Those that are compared, and then the one that is sorted by. */
    public function fields(): FieldNames
    {
        return new FieldNames(...$this->equal, ...$this->sort === null ? [] : [$this->sort]);
    }

    /** @return self|null null when one of its fields is gone, or is in a structure now */
    public function following(FieldSuccession $became): ?self
    {
        $places = array_map(static fn(FieldName $name): string => $became->of(new FieldPath($name->value))->value ?? '', iterator_to_array($this->fields()));

        if (array_any($places, static fn(string $place): bool => $place === '' || str_contains($place, '.'))) {
            return null;
        }

        $names = array_map(static fn(string $place): FieldName => new FieldName($place), $places);
        $sort = $this->sort === null ? null : array_pop($names);

        return new self(new ComparedFields(...$names), $sort);
    }

    /** Whether one index serves both: a list in the order of a field is also one in which the field is compared. */
    public function isServedLike(self $other): bool
    {
        return $this->names() === $other->names();
    }

    /** @return array<string> */
    private function names(): array
    {
        return array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($this->fields()));
    }
}
