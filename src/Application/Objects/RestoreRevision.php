<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionNotKnown;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RestoringRefused;
use App\Application\Objects\Exception\RestoringTooLarge;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\ValueTaken;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;
use Psr\Clock\ClockInterface;

final readonly class RestoreRevision
{
    public function __construct(
        private GetVersionedType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private FitRevision $fitRevision,
        private SaveObject $saveObject,
        private RestoreTogether $restoreTogether,
        private LookBackAtDeletion $lookBack,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @param bool $withDeleted whether what its last deletion did to others is undone too
     *
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws TypeIsMigrating
     * @throws ObjectNotFound
     * @throws RevisionNotFound
     * @throws RevisionNotRestorable
     * @throws RevisionWithoutContent
     * @throws UnexpectedRevision
     * @throws ValueTaken
     * @throws WriteInterrupted
     * @throws DeletionNotKnown
     * @throws RestoringRefused
     * @throws RestoringTooLarge
     */
    public function __invoke(TypeName $typeName, ObjectId $id, RevisionNumber $number, CallerIdentity $caller, ?ExpectedRevision $expected, bool $withDeleted = false): RestoredObject
    {
        return $withDeleted ? $this->together($typeName, $id, $number, $caller, $expected) : $this->transaction->run(function () use ($typeName, $id, $number, $caller, $expected): RestoredObject {
            $type = ($this->getType)($typeName);
            $type->refuseWhileMigrating();

            return new RestoredObject($this->alone($type, $id, $number, $caller, $expected), $this->left($type, $id));
        }, $typeName);
    }

    private function together(TypeName $typeName, ObjectId $id, RevisionNumber $number, CallerIdentity $caller, ?ExpectedRevision $expected): RestoredObject
    {
        $types = $this->restoreTogether->types(($this->getType)($typeName), $id);

        try {
            return $this->transaction->run(function () use ($typeName, $id, $number, $types, $caller, $expected): RestoredObject {
                $type = ($this->getType)($typeName);
                $type->refuseWhileMigrating();

                return ($this->restoreTogether)($type, $id, $number, $types, new Authorship($caller, $this->clock->now()), $expected);
            }, ...$types);
        } catch (ValueTaken $refusal) {
            throw RestoreTogether::taken($refusal->by, $refusal->values);
        }
    }

    private function alone(Type $type, ObjectId $id, RevisionNumber $number, CallerIdentity $caller, ?ExpectedRevision $expected): RevisionNumber
    {
        $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
        $before = $object->revision;
        $isDeleted = $object->content === null;

        // It holds that already, though a migration may have made something else of it than what was written.
        if (!$isDeleted && $before->value === $number->value) {
            return $before;
        }

        $object->restore(($this->fitRevision)($type, $id, $number, $isDeleted), new Authorship($caller, $this->clock->now()), $expected);

        if ($object->revision === $before) {
            return $before;
        }

        $findings = ($this->saveObject)($type, $object);

        return $findings->isEmpty() ? $object->revision : throw RevisionNotRestorable::for($number, $findings, $isDeleted);
    }

    private function left(Type $type, ObjectId $id): LeftObjects
    {
        try {
            $deletion = $this->lookBack->last($type, $id);
        } catch (DeletionNotKnown) {
            return new LeftObjects(new LeftObject(null, LeftReason::NotKnown));
        }

        return $deletion === null ? new LeftObjects() : ($this->lookBack)(new ObjectKey($type->definition->name, $id), $deletion)->asLeft();
    }
}
