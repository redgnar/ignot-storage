<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/** @implements \IteratorAggregate<int, ChoiceOption> */
#[Transparent]
final readonly class ChoiceOptions implements \Countable, \IteratorAggregate
{
    public const int MAX = 200;

    /** @var list<ChoiceOption> */
    private array $options;

    public function __construct(
        #[Constraints(minItems: 1, maxItems: self::MAX)]
        ChoiceOption ...$options,
    ) {
        if ($options === [] || \count($options) > self::MAX) {
            throw new ValueNotValid(\sprintf('A choice has 1 to %d options.', self::MAX));
        }

        $values = array_map(static fn(ChoiceOption $option): string => $option->value, $options);

        if ($values !== array_unique($values)) {
            throw new ValueNotValid('Two options are the same.');
        }

        $this->options = array_values($options);
    }

    public function contain(ChoiceOption $option): bool
    {
        return \in_array($option->value, array_map(static fn(ChoiceOption $one): string => $one->value, $this->options), true);
    }

    public function count(): int
    {
        return \count($this->options);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->options);
    }
}
