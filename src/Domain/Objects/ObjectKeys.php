<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\TypeName;
use App\Domain\Types\TypeNames;

/** Each of them once. */
final readonly class ObjectKeys implements \Countable
{
    /** @var array<string, array<string, ObjectKey>> by type and id */
    private array $keys;

    public function __construct(ObjectKey ...$keys)
    {
        $known = [];

        foreach ($keys as $key) {
            $known[$key->type->value][$key->id->value] = $key;
        }

        $this->keys = $known;
    }

    public static function ofType(TypeName $type, ObjectIds $ids): self
    {
        return new self(...array_map(static fn(ObjectId $id): ObjectKey => new ObjectKey($type, $id), iterator_to_array($ids)));
    }

    public function has(TypeName $type, ObjectId $id): bool
    {
        return isset($this->keys[$type->value][$id->value]);
    }

    public function types(): TypeNames
    {
        return new TypeNames(...array_map(static fn(array $keys): TypeName => array_first($keys)->type, array_values($this->keys)));
    }

    public function idsOf(TypeName $type): ObjectIds
    {
        return new ObjectIds(...array_map(static fn(ObjectKey $key): ObjectId => $key->id, array_values($this->keys[$type->value] ?? [])));
    }

    public function with(self ...$others): self
    {
        return new self(...$this->all(), ...array_merge(...array_map(static fn(self $keys): array => $keys->all(), array_values($others))));
    }

    public function without(self $others): self
    {
        return new self(...array_filter($this->all(), static fn(ObjectKey $key): bool => !$others->has($key->type, $key->id)));
    }

    public function count(): int
    {
        return array_sum(array_map(\count(...), $this->keys));
    }

    /** @return list<ObjectKey> */
    private function all(): array
    {
        return array_merge(...array_map(array_values(...), array_values($this->keys)));
    }
}
