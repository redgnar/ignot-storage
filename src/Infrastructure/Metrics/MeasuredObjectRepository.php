<?php

declare(strict_types=1);

namespace App\Infrastructure\Metrics;

use App\Application\Metrics\RequestMeasures;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Type;

final readonly class MeasuredObjectRepository implements ObjectRepository
{
    public function __construct(private ObjectRepository $objects, private RequestMeasures $measures) {}

    public function find(Type $type, ObjectId $id): ?DataObject
    {
        return $this->objects->find($type, $id);
    }

    public function lock(Type $type, ObjectIds $ids, bool $toDelete): void
    {
        $this->objects->lock($type, $ids, $toDelete);
    }

    public function save(Type $type, DataObject $object): void
    {
        $this->objects->save($type, $object);
        $this->measures->objects(1);
    }

    public function saveAll(ChangedObjects $objects): int
    {
        $changed = $this->objects->saveAll($objects);

        if ($changed > 0) {
            $this->measures->objects($changed);
        }

        return $changed;
    }
}
