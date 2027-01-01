<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionTooLarge;
use App\Application\Objects\Port\DeletionMemory;
use App\Application\Objects\Port\FormerOwnerReader;
use App\Application\Objects\Port\ReferrerReader;
use App\Application\Types\GetType;
use App\Domain\Files\FileRepository;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ClearedReferences;
use App\Domain\Objects\DataObject;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** What a deletion does to others: the steps of every use case that deletes, all in its transaction. */
final readonly class DeleteTogether
{
    public function __construct(
        private GetType $getType,
        private ObjectRepository $objects,
        private ReferrerReader $referrers,
        private FormerOwnerReader $formerOwners,
        private FileRepository $files,
        private LockObjects $lockObjects,
        private DeletionMemory $memory,
    ) {}

    /** @see Deletion::__construct() */
    public function begin(?ObjectId $of, ObjectKeys $written = new ObjectKeys()): Deletion
    {
        return new Deletion(new HeldFields($this->referrers), $of, $written);
    }

    /**
     * Nothing is read under a lock yet, so what is reached can be another one a moment later. takeAlong() looks again.
     *
     * @param ObjectKeys $targets what the written objects will point at
     *
     * @return DeletionReach what is locked now
     */
    public function lock(Deletion $deletion, ObjectKeys $toDelete, bool $erase, ObjectKeys $targets = new ObjectKeys()): DeletionReach
    {
        try {
            $reach = $this->reach($deletion, $toDelete, $erase);
        } catch (DeletionTooLarge|TypeIsMigrating) {
            // Whoever expects another revision, or deleted it before, has to hear that first.
            $reach = new DeletionReach($toDelete);
        }

        ($this->lockObjects)($reach->gone, $reach->cleared->with($deletion->written), $targets);

        return $reach;
    }

    /**
     * Adds what goes with the objects that are deleted already, and what loses a reference.
     *
     * @throws DeletionTooLarge
     * @throws TypeIsMigrating
     */
    public function takeAlong(Deletion $deletion, DeletionReach $locked, bool $erase, Authorship $authorship): void
    {
        $reach = $this->reach($deletion, $deletion->keys(), $erase);

        // Nothing can begin to point at what is locked, so this comes to an end.
        while (!($missing = $reach->beyond($locked))->isEmpty()) {
            ($this->lockObjects)($missing->gone, $missing->cleared);
            $locked = $locked->with($missing);
            $reach = $this->reach($deletion, $deletion->keys(), $erase);
        }

        foreach ($reach->gone->types() as $name) {
            $type = ($this->getType)($name);

            foreach ($reach->gone->idsOf($name) as $id) {
                if (!$deletion->deletes($name, $id)) {
                    $this->deleteDependent($deletion, $type, $id, $erase, $authorship);
                }
            }
        }

        foreach ($reach->cleared->types() as $name) {
            $type = ($this->getType)($name);

            foreach ($reach->cleared->idsOf($name) as $id) {
                $deletion->clear($type, $id);
            }
        }
    }

    /** What keeps them from being deleted, without what goes or is written with them. */
    public function kept(Deletion $deletion, ObjectKeys $gone): ObjectReferrers
    {
        $others = $deletion->keys()->with($deletion->written);
        $kept = [];

        foreach ($gone->types() as $name) {
            foreach ($deletion->fields->of($name, OnDelete::Refuse) as $field) {
                $source = $field->type->definition->name;
                $ids = $this->referrers->pointing($field, $gone->idsOf($name), ObjectReferrers::NAMED + \count($others->idsOf($source)));
                $ids = $ids->without($source, $others)->first(ObjectReferrers::NAMED);

                if (\count($ids) > 0) {
                    $kept[] = new FieldReferrers($field, $ids);
                }
            }
        }

        return new ObjectReferrers(...$kept);
    }

    /** What one of the deleted objects takes along, itself included. */
    public function with(Deletion $deletion, TypeName $type, ObjectId $id): ObjectKeys
    {
        return $this->gone($deletion, ObjectKeys::ofType($type, new ObjectIds($id)), false);
    }

    /** Before the objects are saved, which the writes of others wait for. */
    public function removeFiles(Deletion $deletion, bool $erase, Authorship $authorship): void
    {
        foreach ($deletion->types() as $type) {
            // A deleted object of a versioned type can come back, and needs its files then.
            if ($type->keepsFiles() && ($erase || !$type->definition->versioned)) {
                $this->files->remove($type, $this->files->ofObjects($type, $deletion->idsOf($type->definition->name)), $authorship->at);
            }
        }
    }

    /** @param ObjectKeys $without those that are saved at another place */
    public function changed(Deletion $deletion, Authorship $authorship, ObjectKeys $without = new ObjectKeys()): ChangedObjects
    {
        $gone = $deletion->keys();
        $changed = [];

        foreach ($deletion->types() as $type) {
            foreach ($deletion->deletedOf($type->definition->name) as $object) {
                if (!$without->has($type->definition->name, $object->id)) {
                    $changed[] = ChangedObject::of($type, $object);
                }
            }

            foreach ($deletion->clearedOf($type->definition->name) as $id) {
                $changed[] = ChangedObject::later($type, $id, fn(): DataObject => $this->cleared($deletion, $type, $id, $gone, $authorship));
            }
        }

        return new ChangedObjects(...$changed);
    }

    /** After everything is saved, because only then it is known who lost a reference to what. */
    public function remember(Deletion $deletion): void
    {
        $this->memory->remember($deletion->changes($this->memory->nextId(...)));
    }

    private function cleared(Deletion $deletion, Type $type, ObjectId $id, ObjectKeys $gone, Authorship $authorship): DataObject
    {
        $object = $this->objects->find($type, $id);
        $content = $object->content ?? throw new \LogicException('A locked object is there.');
        $deletion->weigh($content);
        $object->change(ClearedReferences::in($type->definition->fields, $content, $gone), $authorship);
        $targets = ObjectReferences::in($type->definition->fields, $content)->targets();
        $deletion->lose(new ObjectKey($type->definition->name, $id), $object->revision, $targets->without($targets->without($gone)));

        return $object;
    }

    private function deleteDependent(Deletion $deletion, Type $type, ObjectId $id, bool $erase, Authorship $authorship): void
    {
        $dependent = $this->objects->find($type, $id) ?? throw new \LogicException('A locked object is there.');

        $owner = null;

        if ($dependent->content !== null) {
            $deletion->weigh($dependent->content);
            $owner = ObjectKey::ownerIn($type->definition->fields, $dependent->content);
        }

        $erase ? $dependent->erase($authorship) : $dependent->delete($authorship);
        $deletion->delete($type, $dependent, $owner);
    }

    /**
     * @throws DeletionTooLarge
     * @throws TypeIsMigrating
     */
    private function reach(Deletion $deletion, ObjectKeys $begin, bool $erase): DeletionReach
    {
        $gone = $this->gone($deletion, $begin, $erase);
        $cleared = [];

        foreach ($gone->types() as $name) {
            foreach ($deletion->fields->of($name, OnDelete::Clear) as $field) {
                $ids = $this->referrers->pointing($field, $gone->idsOf($name), Deletion::MAX_OBJECTS + 1);
                $cleared[] = self::writable($field->type, $ids, $gone->with($deletion->written));
            }
        }

        $cleared = new ObjectKeys()->with(...$cleared);
        $deletion->refuseIfTooMany(\count($gone) + \count($cleared));

        return new DeletionReach($gone, $cleared);
    }

    /**
     * @throws DeletionTooLarge
     * @throws TypeIsMigrating
     */
    private function gone(Deletion $deletion, ObjectKeys $begin, bool $erase): ObjectKeys
    {
        $gone = $last = $begin;

        while (\count($last) > 0) {
            $deletion->refuseIfTooMany(\count($gone));
            $last = $this->dependents($deletion, $last, $erase)->without($gone)->without($deletion->written);
            $gone = $gone->with($last);
        }

        return $gone;
    }

    private function dependents(Deletion $deletion, ObjectKeys $owners, bool $erase): ObjectKeys
    {
        $limit = Deletion::MAX_OBJECTS + 1;
        $found = [];

        foreach ($owners->types() as $name) {
            $ids = $owners->idsOf($name);

            foreach ($deletion->fields->of($name, OnDelete::Cascade) as $field) {
                $found[] = self::writable($field->type, $this->referrers->dependents($field, $ids, $erase, $limit));
            }

            foreach ($erase ? $this->formerOwners->heldTypes($name, $ids) : [] as $former) {
                $type = ($this->getType)($former);
                $found[] = self::writable($type, $this->formerOwners->dependents($type, $name, $ids, $limit));
            }
        }

        return new ObjectKeys()->with(...$found);
    }

    /** @throws TypeIsMigrating */
    private static function writable(Type $type, ObjectIds $ids, ObjectKeys $without = new ObjectKeys()): ObjectKeys
    {
        $ids = $ids->without($type->definition->name, $without);

        if (\count($ids) > 0) {
            $type->refuseWhileMigrating();
        }

        return ObjectKeys::ofType($type->definition->name, $ids);
    }
}
