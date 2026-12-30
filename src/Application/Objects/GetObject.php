<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class GetObject
{
    public function __construct(private GetType $getType, private ObjectReader $objects, private ObjectRegistry $registry) {}

    /**
     * @throws TypeNotFound
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     */
    public function __invoke(TypeName $typeName, ObjectId $id): ObjectView
    {
        $type = ($this->getType)($typeName);

        $object = $this->objects->read(ObjectQuery::one($type, $id))->last();

        if ($object !== null) {
            return $object;
        }

        return match ($this->registry->presence($type, $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            // It was brought back in between.
            ObjectPresence::There => $this->objects->read(ObjectQuery::one($type, $id))->last() ?? throw ObjectIsDeleted::of($id),
        };
    }
}
