<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** @implements \IteratorAggregate<int, UniqueFields> */
#[Transparent]
final readonly class UniqueRules implements \Countable, \IteratorAggregate
{
    /** Each has an index, and MariaDB allows 64 on a table. */
    public const int MAX = 8;

    /** @var list<UniqueFields> */
    private array $rules;

    public function __construct(
        #[Constraints(maxItems: self::MAX)]
        UniqueFields ...$rules,
    ) {
        if (\count($rules) > self::MAX) {
            throw new ValueNotValid(\sprintf('A type has at most %d entries in "unique".', self::MAX));
        }

        $this->rules = array_values($rules);

        foreach ($this->rules as $index => $rule) {
            if (array_any(\array_slice($this->rules, 0, $index), $rule->mean(...))) {
                throw new ValueNotValid('The same fields are unique together twice.');
            }
        }
    }

    /** @throws ValueNotValid when values of the fields cannot be compared by an index */
    public function checkAgainst(Fields $fields): void
    {
        foreach ($this->rules as $rule) {
            $characters = 0;

            foreach ($rule as $name) {
                $field = $fields->filterable($name) ?? throw new ValueNotValid(\sprintf('Only filterable fields of the type itself can be unique, and "%s" is none.', $name->value));
                $characters += $field->characters();
            }

            if ($characters > Lookups::MAX_CHARACTERS) {
                throw new ValueNotValid(\sprintf('Fields that are unique together can have %d characters.', Lookups::MAX_CHARACTERS));
            }
        }
    }

    public function equals(self $other): bool
    {
        return var_export($this, true) === var_export($other, true);
    }

    public function count(): int
    {
        return \count($this->rules);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rules);
    }
}
