<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\TypeNotVersioned;
use App\Application\Objects\Exception\ValueTaken;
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
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Psr\Clock\ClockInterface;

final readonly class RestoreRevision
{
    public function __construct(
        private GetVersionedType $getType,
        private WriteTransaction $transaction,
        private ObjectRepository $objects,
        private RevisionReader $revisions,
        private TypeRepository $types,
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
     * @throws ValueTaken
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
            $isDeleted = $object->content === null;

            // It holds that already, though a migration may have made something else of it than what was written.
            if ($object->content !== null && $before->value === $number->value) {
                return $before;
            }

            $object->restore($this->fitting($type, $written, $migrated, $isDeleted), new Authorship($caller, $this->clock->now()), $expected);

            if ($object->revision === $before) {
                return $before;
            }

            $findings = ($this->saveObject)($type, $object);

            if (!$findings->isEmpty()) {
                throw RevisionNotRestorable::for($number, $findings, $isDeleted);
            }

            return $object->revision;
        }, $typeName);
    }

    /**
     * What a migration made of it for the present version, or else what was written, or else what the migration made of it.
     *
     * @throws RevisionNotRestorable
     */
    private function fitting(Type $type, SeenRevision $written, ?SeenRevision $migrated, bool $isDeleted): ObjectRevision
    {
        if ($migrated === null) {
            return $this->now($type, $written, $isDeleted);
        }

        if ($migrated->major->value === $type->version->major->value) {
            return $this->now($type, $migrated, $isDeleted);
        }

        try {
            return $this->now($type, $written, $isDeleted);
        } catch (RevisionNotRestorable $refusal) {
            try {
                return $this->now($type, $migrated, $isDeleted);
            } catch (RevisionNotRestorable) {
                throw $refusal;
            }
        }
    }

    /**
     * Another version of the type may have written it. What is not in the definition any more is refused as in any write.
     *
     * @throws RevisionNotRestorable
     */
    private function now(Type $type, SeenRevision $seen, bool $isDeleted): ObjectRevision
    {
        $revision = $seen->revision;

        if ($revision->content === null) {
            return $revision;
        }

        $others = $seen->major->value === $type->version->major->value
            ? ErrorReport::of()
            : OtherFields::in($revision->content, $this->types->history($type)->successionFrom($seen->major), $type->definition->fields);

        try {
            $content = ObjectContentParser::parse($type->definition->fields, $revision->content->toJson());
        } catch (ObjectNotValid $refusal) {
            throw RevisionNotRestorable::for($revision->number, ErrorReport::of(...$others->errors, ...$refusal->findings->errors), $isDeleted);
        }

        return $others->isEmpty()
            ? new ObjectRevision($revision->number, $content, $revision->authorship, $revision->restoredFrom)
            : throw RevisionNotRestorable::for($revision->number, $others, $isDeleted);
    }
}
