<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\Port\WriteTransaction;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\ObjectRevision;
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
        private RevisionReader $revisions,
        private SaveObject $saveObject,
        private ClockInterface $clock,
    ) {}

    /**
     * Repeating it changes nothing.
     *
     * @return RevisionNumber the one the object is at afterwards
     *
     * @throws TypeNotFound
     * @throws TypeNotVersioned
     * @throws TypeIsMigrating
     * @throws ObjectNotFound
     * @throws RevisionNotFound
     * @throws RevisionNotRestorable
     * @throws RevisionWithoutContent
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(TypeName $typeName, ObjectId $id, RevisionNumber $number, CallerIdentity $caller, ?ExpectedRevision $expected): RevisionNumber
    {
        return $this->transaction->run(function () use ($typeName, $id, $number, $caller, $expected): RevisionNumber {
            $type = ($this->getType)($typeName);
            $type->refuseWhileMigrating();
            $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($type->definition->name, $id);
            $everything = VisibleType::everything($type);
            $written = $this->revisions->find($everything, $id, $number) ?? throw RevisionNotFound::of($id, $number);
            $migrated = $written->hasMigrated ? $this->revisions->find($everything, $id, $number, RevisionContent::Migrated) : null;
            $before = $object->revision;

            // It holds that already, though a migration may have made something else of it than what was written.
            if ($object->content !== null && $before->value === $number->value) {
                return $before;
            }

            $object->restore(self::fitting($type, $written, $migrated), new Authorship($caller, $this->clock->now()), $expected);

            if ($object->revision === $before) {
                return $before;
            }

            $findings = ($this->saveObject)($type, $object);

            if (!$findings->isEmpty()) {
                throw RevisionNotRestorable::for($number, $findings);
            }

            return $object->revision;
        }, $typeName);
    }

    /**
     * What a migration made of it for the present version, or else what was written, or else what the migration made of it.
     *
     * @throws RevisionNotRestorable
     */
    private static function fitting(Type $type, SeenRevision $written, ?SeenRevision $migrated): ObjectRevision
    {
        if ($migrated === null) {
            return self::now($type, $written->revision);
        }

        if ($migrated->major->value === $type->version->major->value) {
            return self::now($type, $migrated->revision);
        }

        try {
            return self::now($type, $written->revision);
        } catch (RevisionNotRestorable $refusal) {
            try {
                return self::now($type, $migrated->revision);
            } catch (RevisionNotRestorable) {
                throw $refusal;
            }
        }
    }

    /** Another version of the type may have written it, and what is not in the definition any more is refused as in any write. */
    private static function now(Type $type, ObjectRevision $revision): ObjectRevision
    {
        try {
            $content = $revision->content === null ? null : ObjectContentParser::parse($type->definition->fields, $revision->content->toJson());
        } catch (ObjectNotValid $refusal) {
            throw RevisionNotRestorable::for($revision->number, $refusal->findings);
        }

        return new ObjectRevision($revision->number, $content, $revision->authorship, $revision->restoredFrom);
    }
}
