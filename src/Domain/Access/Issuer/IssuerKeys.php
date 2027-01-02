<?php

declare(strict_types=1);

namespace App\Domain\Access\Issuer;

use App\Domain\Types\Exception\ValueNotValid;

/** @implements \IteratorAggregate<int, IssuerKey> */
final readonly class IssuerKeys implements \IteratorAggregate
{
    public const int MAX = 5;

    /** @var list<IssuerKey> */
    private array $keys;

    public function __construct(IssuerKey ...$keys)
    {
        $ids = array_map(static fn(IssuerKey $key): string => $key->id->value, $keys);

        if ($ids === [] || \count($ids) > self::MAX || $ids !== array_unique($ids)) {
            throw new ValueNotValid(\sprintf('An issuer has 1 to %d keys, each with an id of its own.', self::MAX));
        }

        $this->keys = array_values($keys);
    }

    public function of(KeyId $id): ?IssuerKey
    {
        return array_find($this->keys, static fn(IssuerKey $key): bool => $key->id->value === $id->value);
    }

    /** @return \ArrayIterator<int, IssuerKey> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->keys);
    }
}
