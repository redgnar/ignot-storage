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
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeName;

final readonly class GetObject
{
    public function __construct(private VisibleTypes $types, private SelectionParser $selections, private ReadSelection $readSelection, private ObjectRegistry $registry) {}

    /**
     * @param string $select an empty one asks for every field
     *
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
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
        try {
            return $this->attempt($reader, $typeName, $id, $select);
        } catch (TypeChangedMeanwhile) {
            // The new version is there already, and the next change is far away.
            return $this->attempt($reader, $typeName, $id, $select);
        }
    }

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     * @throws ReadInterrupted
     */
    private function attempt(Reader $reader, TypeName $typeName, ObjectId $id, string $select): ShownObject
    {
        $type = $this->types->find($reader, $typeName);

        return $this->read($reader, $type, $id, $select) ?? match ($this->registry->presence($type, $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            // It was written in between, maybe by another version of the type.
            ObjectPresence::There => $this->read($reader, $this->types->find($reader, $typeName), $id, $select) ?? throw ObjectIsDeleted::of($id),
        };
    }

    /**
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    private function read(Reader $reader, VisibleType $type, ObjectId $id, string $select): ?ShownObject
    {
        $selection = $this->selections->parse($reader, $select, $type);

        return ($this->readSelection)(ObjectQuery::one($type, $id, $selection->fieldsToRead()), $selection)->last();
    }
}
