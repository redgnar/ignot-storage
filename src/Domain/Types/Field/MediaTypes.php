<?php

declare(strict_types=1);

namespace App\Domain\Types\Field;

use App\Domain\Types\Exception\ValueNotValid;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/**
 * What a file field takes: every media type when none is named.
 *
 * @implements \IteratorAggregate<int, MediaType>
 */
#[Transparent]
final readonly class MediaTypes implements \Countable, \IteratorAggregate
{
    public const int MAX = 20;

    /** @var list<MediaType> */
    private array $types;

    public function __construct(
        #[Constraints(minItems: 1, maxItems: self::MAX)]
        MediaType ...$types,
    ) {
        if (\count($types) > self::MAX) {
            throw new ValueNotValid(\sprintf('A file field names at most %d media types.', self::MAX));
        }

        $values = array_map(static fn(MediaType $type): string => $type->value, $types);

        if ($values !== array_unique($values)) {
            throw new ValueNotValid('Two media types are the same.');
        }

        $this->types = array_values($types);
    }

    public function allow(MediaType $type): bool
    {
        return $this->types === [] || array_any($this->types, static fn(MediaType $one): bool => $one->value === $type->value);
    }

    public function count(): int
    {
        return \count($this->types);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->types);
    }
}
