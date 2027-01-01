<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** The objects that are deleted together, and those that lose a reference to them. */
final class Deletion
{
    public const int MAX_OBJECTS = 1000;

    /** Those of the object itself do not count. Writing them is what the writes to the same types wait for. */
    public const int MAX_VALUES = 100_000;

    private int $values = 0;

    /** @var array<string, Type> */
    private array $types = [];

    /** @var array<string, array<string, DataObject>> by type and id */
    private array $deleted = [];

    /** @var array<string, array<string, ObjectId>> by type and id, without the content, which could be too much together */
    private array $cleared = [];

    /**
     * @param HeldFields $fields of one transaction, like the deletion itself
     * @param ObjectId|null $of null when several are deleted
     * @param ObjectKeys $written what the same request puts: it has the content that was sent, so the deletion neither takes it along nor clears it
     */
    public function __construct(public readonly HeldFields $fields, private readonly ?ObjectId $of, public readonly ObjectKeys $written = new ObjectKeys()) {}

    /** @throws DeletionTooLarge */
    public function refuseIfTooMany(int $objects): void
    {
        if ($objects + \count($this->written) > self::MAX_OBJECTS) {
            throw $this->tooLarge();
        }
    }

    public function delete(Type $type, DataObject $object): void
    {
        $name = $type->definition->name->value;
        $this->types[$name] = $type;
        $this->deleted[$name][$object->id->value] = $object;
    }

    public function clear(Type $type, ObjectId $id): void
    {
        $name = $type->definition->name->value;
        $this->types[$name] = $type;
        $this->cleared[$name][$id->value] = $id;
    }

    /** @throws DeletionTooLarge */
    public function weigh(ObjectContent $content): void
    {
        if (($this->values += $content->values->size()) > self::MAX_VALUES) {
            throw $this->tooLarge();
        }
    }

    public function deletes(TypeName $type, ObjectId $id): bool
    {
        return isset($this->deleted[$type->value][$id->value]);
    }

    /** @return ObjectIds of the deleted objects of a type */
    public function idsOf(TypeName $type): ObjectIds
    {
        return new ObjectIds(...array_values(array_map(static fn(DataObject $object): ObjectId => $object->id, $this->deletedOf($type))));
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

    /** @return list<Type> in one order for every deletion */
    public function types(): array
    {
        ksort($this->types, \SORT_STRING);

        return array_values($this->types);
    }

    /** @return array<string, DataObject> */
    public function deletedOf(TypeName $type): array
    {
        return $this->deleted[$type->value] ?? [];
    }

    /** @return array<string, ObjectId> */
    public function clearedOf(TypeName $type): array
    {
        return $this->cleared[$type->value] ?? [];
    }

    private function tooLarge(): DeletionTooLarge
    {
        return DeletionTooLarge::of($this->of, self::MAX_OBJECTS, self::MAX_VALUES);
    }
}
