<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/**
 * The fields no two objects have the same values in. An object without a value in one of them is not compared.
 *
 * @implements \IteratorAggregate<int, FieldName>
 */
#[Transparent]
final readonly class UniqueFields implements \Countable, \IteratorAggregate
{
    public const int MAX = 3;

    /** @var list<FieldName> */
    private array $names;

    public function __construct(
        #[Constraints(minItems: 1, maxItems: self::MAX)]
        FieldName ...$names,
    ) {
        if ($names === [] || \count($names) > self::MAX) {
            throw new ValueNotValid(\sprintf('Between 1 and %d fields are unique together.', self::MAX));
        }

        $this->names = array_values($names);

        if (\count(array_unique($this->sorted())) < \count($names)) {
            throw new ValueNotValid('Fields that are unique together are named once.');
        }
    }

    /** Their order makes no difference to what is unique. */
    public function mean(self $other): bool
    {
        return $this->sorted() === $other->sorted();
    }

    public function first(): FieldName
    {
        return $this->names[0];
    }

    public function count(): int
    {
        return \count($this->names);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->names);
    }

    /** @return list<string> */
    private function sorted(): array
    {
        $names = array_map(static fn(FieldName $name): string => $name->value, $this->names);
        sort($names);

        return $names;
    }
}
