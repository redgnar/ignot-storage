<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class GetObject
{
    public function __construct(private GetType $getType, private ObjectReader $objects) {}

    /**
     * @throws TypeNotFound
     * @throws ObjectNotFound
     */
    public function __invoke(TypeName $typeName, ObjectId $id): ObjectView
    {
        return $this->objects->read(ObjectQuery::one(($this->getType)($typeName), $id))->last() ?? throw ObjectNotFound::of($typeName, $id);
    }
}
