<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** @implements \IteratorAggregate<int, Field> */
#[Transparent]
final readonly class Fields implements \Countable, \IteratorAggregate
{
    public const int MAX = 100;

    /** MariaDB allows 64 indexes on a table. */
    public const int MAX_FILTERABLE = 32;

    /** MariaDB keeps up to 40 bytes of each of their second columns on the page of the row, which has 8 KB. */
    public const int MAX_SEARCHABLE = 32;

    /** Structures and lists: each has a table of its own, and reading an object reads them all. */
    public const int MAX_PARTS = 10;

    /**
     * MariaDB logs an update on one page of 16 KB: the part of the old row kept in place, up to
     * 8 KB, and every indexed value in full. A character takes up to four bytes.
     */
    public const int MAX_FILTERABLE_CHARACTERS = 1500;

    /** @var list<Field> */
    private array $fields;

    public function __construct(
        #[Constraints(minItems: 1, maxItems: self::MAX)]
        Field ...$fields,
    ) {
        if ($fields === [] || \count($fields) > self::MAX) {
            throw new ValueNotValid(\sprintf('A type has 1 to %d fields.', self::MAX));
        }

        $names = array_map(static fn(Field $field): string => $field->name->value, $fields);

        if ($names !== array_unique($names)) {
            throw new ValueNotValid('Two fields have the same name.');
        }

        if (\count(array_filter($fields, static fn(Field $field): bool => $field instanceof StructureField || $field instanceof ListField)) > self::MAX_PARTS) {
            throw new ValueNotValid(\sprintf('A type has at most %d structures and lists together.', self::MAX_PARTS));
        }

        $filterable = array_filter($fields, static fn(Field $field): bool => $field instanceof SimpleField && $field->filterable);

        if (\count($filterable) > self::MAX_FILTERABLE) {
            throw new ValueNotValid(\sprintf('At most %d fields can be filterable.', self::MAX_FILTERABLE));
        }

        if (array_sum(array_map(static fn(SimpleField $field): int => $field->characters(), $filterable)) > self::MAX_FILTERABLE_CHARACTERS) {
            throw new ValueNotValid(\sprintf('Filterable fields can have %d characters together.', self::MAX_FILTERABLE_CHARACTERS));
        }

        if (\count(array_filter($fields, static fn(Field $field): bool => $field instanceof TextField && $field->searchable)) > self::MAX_SEARCHABLE) {
            throw new ValueNotValid(\sprintf('At most %d fields can be searchable.', self::MAX_SEARCHABLE));
        }

        if (\count(array_filter($fields, self::isOwner(...))) > 1) {
            throw new ValueNotValid('The objects of a type are deleted with one other object only.');
        }

        $this->fields = array_values($fields);
    }

    /**
     * Whether a structure or a list can be made of them.
     *
     * @param bool $required whether it always has to have a value
     */
    public function checkInside(bool $required): void
    {
        if ($this->owner() !== null) {
            throw new ValueNotValid('Only a field of the object itself can say with what it is deleted.');
        }

        $canBeEmpty = array_all($this->fields, static fn(Field $field): bool => !$field->required);

        if ($required && $canBeEmpty && array_any($this->fields, static fn(Field $field): bool => $field instanceof ReferenceField && $field->onDelete === OnDelete::Clear)) {
            throw new ValueNotValid('Clearing a reference could leave a required value empty.');
        }
    }

    /** The one of this name, when objects can be found by its value. */
    public function filterable(FieldName $name): ?SimpleField
    {
        $field = $this->named($name);

        return $field instanceof SimpleField && $field->filterable ? $field : null;
    }

    public function named(FieldName $name): ?Field
    {
        return array_find($this->fields, static fn(Field $field): bool => $field->name->value === $name->value);
    }

    /** What the objects depend on: they are deleted with the object it points at. */
    public function owner(): ?ReferenceField
    {
        return array_find($this->fields, self::isOwner(...));
    }

    /** Also those inside structures and lists count. */
    public function haveFiles(): bool
    {
        return array_any($this->fields, static fn(Field $field): bool => match (true) {
            $field instanceof StructureField => $field->fields->haveFiles(),
            $field instanceof ListField => $field->fields()->haveFiles(),
            default => $field instanceof FileField,
        });
    }

    /** @phpstan-assert-if-true ReferenceField $field */
    private static function isOwner(Field $field): bool
    {
        return $field instanceof ReferenceField && $field->onDelete === OnDelete::Cascade;
    }

    /** Whether one of them has a value whenever one of the others has, of which these are a part. */
    public function fillAsMuchAs(self $all): bool
    {
        return \count($this) === \count($all) || array_any($this->fields, static fn(Field $field): bool => $field->required);
    }

    public function first(): self
    {
        return new self($this->fields[0]);
    }

    public function count(): int
    {
        return \count($this->fields);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->fields);
    }
}
