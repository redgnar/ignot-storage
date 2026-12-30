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

    /** Each of them has a table of its own, and reading an object joins them all. */
    public const int MAX_STRUCTURES = 10;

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

        if (\count(array_filter($fields, static fn(Field $field): bool => $field instanceof StructureField)) > self::MAX_STRUCTURES) {
            throw new ValueNotValid(\sprintf('A type has at most %d structures.', self::MAX_STRUCTURES));
        }

        $filterable = array_filter($fields, static fn(Field $field): bool => $field instanceof SimpleField && $field->filterable);

        if (\count($filterable) > self::MAX_FILTERABLE) {
            throw new ValueNotValid(\sprintf('At most %d fields can be filterable.', self::MAX_FILTERABLE));
        }

        if (array_sum(array_map(static fn(SimpleField $field): int => $field->characters(), $filterable)) > self::MAX_FILTERABLE_CHARACTERS) {
            throw new ValueNotValid(\sprintf('Filterable fields can have %d characters together.', self::MAX_FILTERABLE_CHARACTERS));
        }

        $this->fields = array_values($fields);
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
