<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Port\ObjectRegistry;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Exception\ObjectIsDeleted;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

final readonly class GetObject
{
    public function __construct(private GetType $getType, private SelectionParser $selections, private ReadSelection $readSelection, private ObjectRegistry $registry) {}

    /**
     * @param string $select an empty one asks for every field
     *
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws QueryNotValid
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     * @throws ReadInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, string $select = ''): ShownObject
    {
        try {
            return $this->attempt($typeName, $id, $select);
        } catch (TypeChangedMeanwhile) {
            // The new version is there already, and the next change is far away.
            return $this->attempt($typeName, $id, $select);
        }
    }

    /**
     * @throws TypeNotFound
     * @throws TypeChangedMeanwhile
     * @throws QueryNotValid
     * @throws ObjectNotFound
     * @throws ObjectIsDeleted
     * @throws ReadInterrupted
     */
    private function attempt(TypeName $typeName, ObjectId $id, string $select): ShownObject
    {
        $type = ($this->getType)($typeName);

        return $this->read($type, $id, $select) ?? match ($this->registry->presence($type, $id)) {
            ObjectPresence::Never => throw ObjectNotFound::of($typeName, $id),
            ObjectPresence::Deleted => throw ObjectIsDeleted::of($id),
            // It was written in between, maybe by another version of the type.
            ObjectPresence::There => $this->read(($this->getType)($typeName), $id, $select) ?? throw ObjectIsDeleted::of($id),
        };
    }

    /**
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    private function read(Type $type, ObjectId $id, string $select): ?ShownObject
    {
        $selection = $this->selections->parse($select, $type);

        return ($this->readSelection)(ObjectQuery::one($type, $id, $selection->fieldsToRead()), $selection)->last();
    }
}
