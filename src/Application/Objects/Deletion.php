<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** The objects one deletion changes: those that go, and those that lose a reference. */
final class Deletion
{
    public const int MAX_OBJECTS = 1000;

    /** @var array<string, Type> */
    private array $types = [];

    /** @var array<string, array<string, DataObject>> by type and id */
    private array $deleted = [];

    /** @var array<string, array<string, DataObject>> by type and id */
    private array $cleared = [];

    public function __construct(private readonly ObjectId $of) {}

    /** @throws DeletionTooLarge */
    public function delete(Type $type, DataObject $object): void
    {
        $name = $type->definition->name->value;
        $this->types[$name] = $type;
        $this->deleted[$name][$object->id->value] = $object;
        $this->checkSize();
    }

    /** @throws DeletionTooLarge */
    public function clear(Type $type, DataObject $object): void
    {
        $name = $type->definition->name->value;
        $this->types[$name] = $type;
        $this->cleared[$name][$object->id->value] = $object;
        $this->checkSize();
    }

    public function clears(TypeName $type, ObjectId $id): bool
    {
        return isset($this->cleared[$type->value][$id->value]);
    }

    /** @return ObjectIds of the deleted objects of a type */
    public function idsOf(TypeName $type): ObjectIds
    {
        return new ObjectIds(...array_values(array_map(static fn(DataObject $object): ObjectId => $object->id, $this->deleted[$type->value] ?? [])));
    }

    /** @return ObjectKeys of the deleted objects */
    public function keys(): ObjectKeys
    {
        $keys = [];

        foreach ($this->deleted as $name => $objects) {
            foreach ($objects as $object) {
                $keys[] = new ObjectKey($this->types[$name]->definition->name, $object->id);
            }
        }

        return new ObjectKeys(...$keys);
    }

    /** @return list<Type> of the deleted objects */
    public function types(): array
    {
        return array_values(array_intersect_key($this->types, $this->deleted));
    }

    /**
     * In one order for every deletion, so that two of them cannot wait for each other.
     *
     * @return \Generator<int, array{Type, DataObject}>
     */
    public function inOrder(): \Generator
    {
        ksort($this->types, \SORT_STRING);

        foreach ($this->types as $name => $type) {
            foreach (($this->deleted[$name] ?? []) + ($this->cleared[$name] ?? []) as $object) {
                yield [$type, $object];
            }
        }
    }

    private function checkSize(): void
    {
        if (array_sum(array_map(\count(...), [...array_values($this->deleted), ...array_values($this->cleared)])) > self::MAX_OBJECTS) {
            throw DeletionTooLarge::of($this->of, self::MAX_OBJECTS);
        }
    }
}
