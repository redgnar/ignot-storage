<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\SimpleField;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** @implements \IteratorAggregate<int, Lookup> */
#[Transparent]
final readonly class Lookups implements \Countable, \IteratorAggregate
{
    /** Each has an index, and MariaDB allows 64 on a table. */
    public const int MAX = 8;

    /** Of one lookup: PostgreSQL allows 2704 bytes in a key, four for a character, and the order and the id are in it too. */
    public const int MAX_CHARACTERS = 650;

    /** @var list<Lookup> */
    private array $lookups;

    public function __construct(
        #[Constraints(maxItems: self::MAX)]
        Lookup ...$lookups,
    ) {
        if (\count($lookups) > self::MAX) {
            throw new ValueNotValid(\sprintf('A type has at most %d lookups.', self::MAX));
        }

        $this->lookups = array_values($lookups);

        foreach ($this->lookups as $index => $lookup) {
            if (array_any(\array_slice($this->lookups, 0, $index), $lookup->isServedLike(...))) {
                throw new ValueNotValid('Two lookups have the same fields in the same order.');
            }
        }
    }

    /** @throws ValueNotValid when the fields cannot serve them */
    public function checkAgainst(Fields $fields): void
    {
        foreach ($this->lookups as $lookup) {
            $characters = 0;

            foreach ($lookup->fields() as $name) {
                $field = array_find(iterator_to_array($fields), static fn(Field $field): bool => $field->name->value === $name->value);

                if (!$field instanceof SimpleField || !$field->filterable) {
                    throw new ValueNotValid(\sprintf('A lookup needs filterable fields of the type itself, and "%s" is none.', $name->value));
                }

                $characters += $field->characters();
            }

            if ($characters > self::MAX_CHARACTERS) {
                throw new ValueNotValid(\sprintf('The fields of a lookup can have %d characters together.', self::MAX_CHARACTERS));
            }
        }
    }

    public function equals(self $other): bool
    {
        return var_export($this, true) === var_export($other, true);
    }

    public function count(): int
    {
        return \count($this->lookups);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->lookups);
    }
}
