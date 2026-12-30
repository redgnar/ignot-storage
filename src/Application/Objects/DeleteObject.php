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
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\ReferenceValue;
use Psr\Clock\ClockInterface;

final readonly class DeleteObject
{
    public function __construct(
        private GetType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private ReferrerReader $referrers,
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
     * @throws TypeNotErasable
     * @throws ObjectNotFound
     * @throws ObjectReferenced
     * @throws DeletionTooLarge
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, bool $erase, CallerIdentity $caller, ?ExpectedRevision $expected = null): RevisionNumber
    {
        $type = ($this->getType)($typeName);

        if ($erase && !$type->definition->erasable) {
            throw TypeNotErasable::named($typeName);
        }

        return $this->transaction->run(function () use ($type, $id, $erase, $caller, $expected): RevisionNumber {
            $object = $this->objects->findToDelete($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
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
            $this->save($deletion, $authorship);

            return $object->revision;
        });
    }

    private function addDependents(Deletion $deletion, TypeName $ownerType, ObjectIds $owners, bool $erase, Authorship $authorship): void
    {
        foreach ($this->referrers->fields($ownerType) as $field) {
            if ($field->onDelete !== OnDelete::Cascade) {
                continue;
            }

            $added = [];
            $dependents = $this->referrers->dependents($field, $owners, $erase, Deletion::MAX_OBJECTS + 1);
            // One by one they would take long enough for a deadlock with those that write them.
            $this->objects->lock($field->type, $dependents, true);

            foreach ($dependents as $id) {
                if ($deletion->deletes($field->type->definition->name, $id)) {
                    continue;
                }

                $dependent = $this->objects->find($field->type, $id);

                // Until it was locked, it could still get another owner.
                if ($dependent !== null && self::dependsOn($dependent, $field, $owners) && self::remove($dependent, $erase, $authorship)) {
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
                $deletion->clear($field->type, $id);
            }

            $this->objects->lock($field->type, $cleared, false);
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
            foreach ($this->referrers->fields($type->definition->name) as $field) {
                if ($field->onDelete === $rule) {
                    yield $field => $deletion->idsOf($type->definition->name);
                }
            }
        }
    }

    private static function dependsOn(DataObject $object, PointingField $field, ObjectIds $owners): bool
    {
        $owner = $object->content === null ? null : $field->field->valueIn($object->content);

        return $object->content === null || ($owner instanceof ReferenceValue && $owners->has($owner->id));
    }

    /** @return bool whether there was anything to remove */
    private static function remove(DataObject $object, bool $erase, Authorship $authorship, ?ExpectedRevision $expected = null): bool
    {
        $before = $object->revision;
        $erase ? $object->erase($authorship, $expected) : $object->delete($authorship, $expected);

        return $object->revision !== $before;
    }
}
