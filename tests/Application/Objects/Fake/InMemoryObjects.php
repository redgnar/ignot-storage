<?php

declare(strict_types=1);

namespace App\Tests\Application\Objects\Fake;

use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;

final class InMemoryObjects implements ObjectRepository
{
    /** @var list<string> the operation, the type and the revision */
    public array $changes = [];

    /** @var array<string, DataObject> */
    private array $objects = [];

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        $object = $this->objects[self::key($type, $id)] ?? null;

        return $object === null ? null : clone $object;
    }

    public function add(Type $type, DataObject $object): void
    {
        $this->keep('create', $type, $object);
    }

    public function update(Type $type, DataObject $object): void
    {
        $this->keep('update', $type, $object);
    }

    private function keep(string $operation, Type $type, DataObject $object): void
    {
        $this->objects[self::key($type, $object->id)] = clone $object;
        $this->changes[] = \sprintf('%s %s %d', $operation, $type->definition->name->value, $object->revision->value);
    }

    private static function key(Type $type, ObjectId $id): string
    {
        return $type->definition->name->value . ' ' . $id->value;
    }
}
