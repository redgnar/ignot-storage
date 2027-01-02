<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Filter\ComparisonOperator;
use App\Application\Objects\Filter\EntryFilter;
use App\Application\Objects\Filter\FieldComparison;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\ReferenceValue;

final readonly class GetReferrers
{
    public function __construct(private VisibleTypes $types, private ObjectRegistry $registry, private PointingFieldReader $pointing, private ObjectReader $objects) {}

    /**
     * Without what the reader cannot see, and without the fields and the types that do not exist for them.
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     * @throws ReadInterrupted
     * @throws TypeChangedMeanwhile
     */
    public function __invoke(Reader $reader, TypeName $typeName, ObjectId $id): ObjectReferrers
    {
        match ($this->registry->presence($this->types->find($reader, $typeName), $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            ObjectPresence::There => null,
        };

        $itself = new ObjectKeys(new ObjectKey($typeName, $id));
        $fields = [];

        foreach ($this->pointing->fields($typeName) as $field) {
            $type = $this->types->through($reader, $field);

            if ($type !== null) {
                $fields[] = [$field, $type];
            }
        }

        return $this->objects->snapshot(static fn(ObjectSnapshot $snapshot): ObjectReferrers => new ObjectReferrers(...array_map(
            static fn(array $one): FieldReferrers => new FieldReferrers(
                $one[0],
                $snapshot->ids(self::pointingAt($id, ...$one))->without($one[0]->type->definition->name, $itself)->first(ObjectReferrers::NAMED),
            ),
            $fields,
        )));
    }

    private static function pointingAt(ObjectId $id, PointingField $field, VisibleType $type): ObjectQuery
    {
        $points = new FieldComparison($field->field, ComparisonOperator::Equal, new ReferenceValue($id));

        return ObjectQuery::page(
            $type,
            $type->type->definition->fields->first(),
            $field->field->part instanceof ListField ? new EntryFilter($field->field->part, $points, true) : $points,
            new ObjectSort(),
            // One of them can be the object itself.
            new PageSize(ObjectReferrers::NAMED + 1),
            null,
        );
    }
}
