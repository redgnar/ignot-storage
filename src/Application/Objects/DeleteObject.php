<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\ObjectReferenced;
use App\Application\Objects\Exception\TypeNotErasable;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Files\FileRepository;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\ClearedReferences;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class DeleteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private ReferrerReader $referrers,
        private FileRepository $files,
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

            $this->objects->lock($type, new ObjectIds($id), true);
            $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
            $authorship = new Authorship($caller, $this->clock->now());

            if (!self::remove($object, $erase, $authorship, $expected)) {
                return $object->revision;
            }

            $deletion = new Deletion($id);
            $deletion->delete($type, $object);
            $this->addDependents($deletion, $type->definition->name, new ObjectIds($id), $erase, $authorship);
            // From here on nothing can start to point at what is deleted.
            $this->refuseIfKept($deletion, $id);
            $this->lockWhatIsCleared($deletion);
            $this->removeFiles($deletion, $erase, $authorship);
            $this->save($deletion, $authorship);

            return $object->revision;
        }, $typeName);
    }

    private function addDependents(Deletion $deletion, TypeName $ownerType, ObjectIds $owners, bool $erase, Authorship $authorship): void
    {
        foreach ($this->referrers->heldFields($ownerType) as $field) {
            if ($field->onDelete !== OnDelete::Cascade) {
                continue;
            }

            $added = [];
            $dependents = $this->referrers->dependents($field, $owners, $erase, Deletion::MAX_OBJECTS + 1);

            if (\count($dependents) > 0) {
                $field->type->refuseWhileMigrating();
            }

            // One by one they would take long enough for a deadlock with those that write them.
            $this->objects->lock($field->type, $dependents, true);
            // Until it was locked, one could still get another owner.
            $locked = $this->referrers->dependents($field, $owners, $erase, Deletion::MAX_OBJECTS + 1);

            foreach ($dependents as $id) {
                if (!$locked->has($id) || $deletion->deletes($field->type->definition->name, $id)) {
                    continue;
                }

                $dependent = $this->objects->find($field->type, $id) ?? throw new \LogicException('A locked object is there.');

                if ($dependent->content !== null) {
                    $deletion->weigh($dependent->content);
                }

                if (self::remove($dependent, $erase, $authorship)) {
                    $deletion->delete($field->type, $dependent);
                    $added[] = $id;
                }
            }

            if ($added !== []) {
                $this->addDependents($deletion, $field->type->definition->name, new ObjectIds(...$added), $erase, $authorship);
            }
        }
    }

    /** @throws ObjectReferenced */
    private function refuseIfKept(Deletion $deletion, ObjectId $id): void
    {
        $kept = [];

        foreach ($this->pointingAt($deletion, OnDelete::Refuse) as $field => $targets) {
            $source = $field->type->definition->name;
            $ids = $this->referrers->pointing($field, $targets, ObjectReferrers::NAMED + \count($deletion->idsOf($source)));
            $ids = $ids->without($source, $deletion->keys())->first(ObjectReferrers::NAMED);

            if (\count($ids) > 0) {
                $kept[] = new FieldReferrers($field, $ids);
            }
        }

        if ($kept !== []) {
            throw ObjectReferenced::by(new ObjectReferrers(...$kept), $id);
        }
    }

    private function lockWhatIsCleared(Deletion $deletion): void
    {
        $gone = $deletion->keys();

        foreach ($this->pointingAt($deletion, OnDelete::Clear) as $field => $targets) {
            $cleared = $this->referrers->pointing($field, $targets, Deletion::MAX_OBJECTS + 1)->without($field->type->definition->name, $gone);

            foreach ($cleared as $id) {
                $field->type->refuseWhileMigrating();
                $deletion->clear($field->type, $id);
            }

            $this->objects->lock($field->type, $cleared, false);
        }
    }

    /** Before the objects are saved, which the writes of others wait for. */
    private function removeFiles(Deletion $deletion, bool $erase, Authorship $authorship): void
    {
        foreach ($deletion->types() as $type) {
            // A deleted object of a versioned type can come back, and needs its files then.
            if ($type->keepsFiles() && ($erase || !$type->definition->versioned)) {
                $this->files->remove($type, $this->files->ofObjects($type, $deletion->idsOf($type->definition->name)), $authorship->at);
            }
        }
    }

    private function save(Deletion $deletion, Authorship $authorship): void
    {
        $gone = $deletion->keys();

        foreach ($deletion->types() as $type) {
            foreach ($deletion->deletedOf($type->definition->name) as $object) {
                $this->objects->save($type, $object);
            }

            foreach ($deletion->clearedOf($type->definition->name) as $id) {
                $object = $this->objects->find($type, $id);

                // Until it was locked, it could be deleted, or stop to point here.
                if ($object?->content !== null) {
                    $deletion->weigh($object->content);
                    $object->change(ClearedReferences::in($type->definition->fields, $object->content, $gone), $authorship);
                    $this->objects->save($type, $object);
                }
            }
        }
    }

    /** @return \Generator<PointingField, ObjectIds> with the deleted objects each field can point at */
    private function pointingAt(Deletion $deletion, OnDelete $rule): \Generator
    {
        foreach ($deletion->types() as $type) {
            foreach ($this->referrers->heldFields($type->definition->name) as $field) {
                if ($field->onDelete === $rule) {
                    yield $field => $deletion->idsOf($type->definition->name);
                }
            }
        }
    }

    /** @return bool whether there was anything to remove */
    private static function remove(DataObject $object, bool $erase, Authorship $authorship, ?ExpectedRevision $expected = null): bool
    {
        $before = $object->revision;
        $erase ? $object->erase($authorship, $expected) : $object->delete($authorship, $expected);

        return $object->revision !== $before;
    }
}
