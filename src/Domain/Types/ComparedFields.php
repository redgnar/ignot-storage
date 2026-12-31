<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Transparent;

/**
 * The fields a lookup compares with one value each. Their order matters: the first ones alone are a lookup too.
 *
 * @implements \IteratorAggregate<int, FieldName>
 */
#[Transparent]
final readonly class ComparedFields implements \Countable, \IteratorAggregate
{
    public const int MAX = 3;

    /** @var list<FieldName> */
    private array $names;

    public function __construct(
        #[Constraints(minItems: 1, maxItems: self::MAX)]
        FieldName ...$names,
    ) {
        if ($names === [] || \count($names) > self::MAX) {
            throw new ValueNotValid(\sprintf('A lookup compares 1 to %d fields.', self::MAX));
        }

        $this->names = array_values($names);
    }

    public function count(): int
    {
        return \count($this->names);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->names);
    }
}
