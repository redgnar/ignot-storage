<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class GetObject
{
    public function __construct(private VisibleTypes $types, private SelectionParser $selections, private ReadSelection $read, private ObjectRegistry $registry) {}

    /**
     * @param string $select an empty one asks for every field
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     * @throws ReadInterrupted
     */
    public function __invoke(Reader $reader, TypeName $typeName, ObjectId $id, string $select = ''): ShownObject
    {
        $type = $this->types->find($reader, $typeName);
        $selection = $this->selections->parse($reader, $select, $type);
        $query = ObjectQuery::one($type, $id, $selection->fieldsToRead());
        $object = ($this->read)($query, $selection)->last();

        if ($object !== null) {
            return $object;
        }

        return match ($this->registry->presence($type, $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            // It was brought back in between.
            ObjectPresence::There => ($this->read)($query, $selection)->last() ?? throw ObjectIsDeleted::of($id),
        };
    }
}
