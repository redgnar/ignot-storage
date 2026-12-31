<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Filter\ObjectFilter;
use App\Application\PageSize;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;

/** What every read of objects is turned into, whoever asks and however. */
final readonly class ObjectQuery
{
    /**
     * @param ObjectFilter|null $rows what else they have to meet, whoever asks
     * @param ObjectIds|null $ids null for objects of any id
     * @param PageSize|null $size null for all of those with the ids
     */
    private function __construct(
        public Type $type,
        public ?ObjectFilter $rows,
        public Fields $fields,
        public ?ObjectIds $ids,
        public ?ObjectFilter $filter,
        public ObjectSort $sort,
        public ?PageSize $size,
        public ?PagePosition $after,
    ) {}

    /** @param Fields|null $fields null for all of them */
    public static function one(VisibleType $type, ObjectId $id, ?Fields $fields = null): self
    {
        return new self($type->type, $type->rows, $fields ?? $type->type->definition->fields, new ObjectIds($id), null, new ObjectSort(), new PageSize(1), null);
    }

    public static function named(VisibleType $type, Fields $fields, ObjectIds $ids): self
    {
        return new self($type->type, $type->rows, $fields, $ids, null, new ObjectSort(), null, null);
    }

    public static function page(VisibleType $type, Fields $fields, ?ObjectFilter $filter, ObjectSort $sort, PageSize $size, ?PagePosition $after): self
    {
        return new self($type->type, $type->rows, $fields, null, $filter, $sort, $size, $after);
    }
}
