<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Port\RevisionReader;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;

/** Reads a revision as content of the present version of its type. */
final readonly class FitRevision
{
    public function __construct(private RevisionReader $revisions, private TypeRepository $types) {}

    /**
     * @param bool $isDeleted whether the object is
     *
     * @return ObjectRevision without a content when it was a deletion
     *
     * @throws RevisionNotFound
     * @throws RevisionNotRestorable
     */
    public function __invoke(Type $type, ObjectId $id, RevisionNumber $number, bool $isDeleted): ObjectRevision
    {
        $everything = VisibleType::everything($type);
        $written = $this->revisions->find($everything, $id, $number) ?? throw RevisionNotFound::of($id, $number);

        return $this->fitting($type, $written, $written->hasMigrated ? $this->revisions->find($everything, $id, $number, RevisionContent::Migrated) : null, $isDeleted);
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
