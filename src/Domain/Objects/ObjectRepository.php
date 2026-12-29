<?php

declare(strict_types=1);

namespace App\Domain\Objects;

use App\Domain\Types\Type;

/** Every method belongs in one transaction: what find() read stays as it is until its end. */
interface ObjectRepository
{
    public function find(Type $type, ObjectId $id): ?DataObject;

    public function add(Type $type, DataObject $object): void;

    public function update(Type $type, DataObject $object): void;
}
