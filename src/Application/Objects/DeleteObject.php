<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\TypeNotErasable;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class DeleteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private DeleteTogether $deleteTogether,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @param bool $erase whether the content of the revisions goes too
     *
     * @return RevisionNumber the one the object is at afterwards
     *
     * @throws TypeNotFound
     * @throws TypeIsMigrating also when an object of another type would be changed with it
     * @throws TypeNotErasable
     * @throws ObjectNotFound
     * @throws ObjectReferenced
     * @throws DeletionTooLarge
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, bool $erase, CallerIdentity $caller, ?ExpectedRevision $expected = null): RevisionNumber
    {
        return $this->transaction->run(function () use ($typeName, $id, $erase, $caller, $expected): RevisionNumber {
            $type = ($this->getType)($typeName);
            $type->refuseWhileMigrating();

            if ($erase && !$type->definition->erasable) {
                throw TypeNotErasable::named($typeName);
            }

            $deletion = $this->deleteTogether->begin($id);
            $locked = $this->deleteTogether->lock($deletion, new ObjectKeys(new ObjectKey($typeName, $id)), $erase);
            $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
            $authorship = new Authorship($caller, $this->clock->now());
            $before = $object->revision;
            $erase ? $object->erase($authorship, $expected) : $object->delete($authorship, $expected);

            if ($object->revision === $before) {
                return $before;
            }

            $deletion->delete($type, $object);
            $this->deleteTogether->takeAlong($deletion, $locked, $erase, $authorship);
            $kept = $this->deleteTogether->kept($deletion, $deletion->keys());

            if (\count($kept) > 0) {
                throw ObjectReferenced::by($kept, $id);
            }

            $this->deleteTogether->removeFiles($deletion, $erase, $authorship);
            $this->objects->saveAll($this->deleteTogether->changed($deletion, $authorship));

            // What is erased never comes back.
            if (!$erase) {
                $this->deleteTogether->remember($deletion);
            }

            return $object->revision;
        }, $typeName);
    }
}
