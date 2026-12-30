<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\TypeName;

final readonly class GetReferrers
{
    public function __construct(private GetType $getType, private ObjectRegistry $registry, private ReferrerReader $referrers) {}

    /**
     * @throws TypeNotFound
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     */
    public function __invoke(TypeName $typeName, ObjectId $id): ObjectReferrers
    {
        match ($this->registry->presence(($this->getType)($typeName), $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            ObjectPresence::There => null,
        };
        $itself = new ObjectKeys(new ObjectKey($typeName, $id));
        $found = [];

        foreach ($this->referrers->fields($typeName) as $field) {
            $ids = $this->referrers->pointing($field, new ObjectIds($id), ObjectReferrers::NAMED + 1);
            $found[] = new FieldReferrers($field, $ids->without($field->type->definition->name, $itself)->first(ObjectReferrers::NAMED));
        }

        return new ObjectReferrers(...$found);
    }
}
