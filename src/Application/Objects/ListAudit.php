<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\TypeNotAudited;
use App\Application\Objects\Port\AuditReader;
use App\Application\Objects\Port\ObjectReader;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class ListAudit
{
    public function __construct(private GetType $getType, private AuditReader $audit, private ObjectReader $objects) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotAudited
     * @throws ObjectNotFound
     */
    public function __invoke(TypeName $typeName, ObjectId $id, PageSize $size, ?ChangeNumber $cursor): AuditPage
    {
        $type = ($this->getType)($typeName);

        if (!$type->definition->audited) {
            throw TypeNotAudited::named($typeName);
        }

        $found = $this->audit->list($type, $id, $size, $cursor);

        // A cursor can also point beyond the oldest entry of an object that is there.
        if (\count($found) === 0 && \count($this->objects->read(ObjectQuery::one($type, $id))) === 0) {
            throw ObjectNotFound::of($typeName, $id);
        }

        $page = $found->first($size);

        return new AuditPage($page, \count($found) > \count($page) ? $page->last()?->change : null);
    }
}
