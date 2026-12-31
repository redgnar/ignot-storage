<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\TypeNotAudited;
use App\Application\Objects\Port\AuditReader;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class ListAudit
{
    public function __construct(private VisibleTypes $types, private AuditReader $audit, private ObjectRegistry $registry) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws TypeNotAudited
     * @throws ObjectNotFound
     */
    public function __invoke(Reader $reader, TypeName $typeName, ObjectId $id, PageSize $size, ?ChangeNumber $cursor): AuditPage
    {
        $type = $this->types->find($reader, $typeName);

        if (!$type->type->definition->audited) {
            throw TypeNotAudited::named($typeName);
        }

        $found = $this->audit->list($type, $id, $size, $cursor);

        // A cursor can also point beyond the oldest entry of an object that is there.
        if (\count($found) === 0 && $this->registry->presence($type, $id) === ObjectPresence::Never) {
            throw ObjectNotFound::of($typeName, $id);
        }

        $page = $found->first($size);

        return new AuditPage($page, \count($found) > \count($page) ? $page->last()?->change : null);
    }
}
