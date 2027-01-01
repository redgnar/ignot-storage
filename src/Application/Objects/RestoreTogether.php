<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\DeletionNotKnown;
use App\Application\Objects\Exception\ObjectNotFound;
use App\Application\Objects\Exception\RestoringRefused;
use App\Application\Objects\Exception\RestoringTooLarge;
use App\Application\Objects\Exception\RevisionNotFound;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Types\GetType;
use App\Domain\Objects\Authorship;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ClearedReferences;
use App\Domain\Objects\Exception\RevisionWithoutContent;
use App\Domain\Objects\Exception\UnexpectedRevision;
use App\Domain\Objects\ExpectedRevision;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Objects\ObjectRepository;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Type;
use App\Domain\Types\TypeNames;

/** Restores an object with what its last deletion took along, and sets the references it cleared: all of it, or nothing. */
final readonly class RestoreTogether
{
    /** The contents are in the memory together. */
    public const int MAX_BYTES = 16 * 1024 ** 2;

    public function __construct(
        private GetType $getType,
        private LookBackAtDeletion $lookBack,
        private FitRevision $fitRevision,
        private LockObjects $lockObjects,
        private ObjectRepository $objects,
        private SaveObjects $saveObjects,
        private CheckValues $checkValues,
    ) {}

    /** Before the transaction, which needs them at its beginning. */
    public function types(Type $type, ObjectId $id): TypeNames
    {
        try {
            return new TypeNames($type->definition->name, ...$this->lookBack->last($type, $id)->types ?? []);
        } catch (DeletionNotKnown) {
            return new TypeNames($type->definition->name);
        }
    }

    /**
     * @param TypeNames $types those that cannot change until the end
     *
     * @throws DeletionNotKnown
     * @throws ObjectNotFound
     * @throws RestoringRefused
     * @throws RestoringTooLarge
     * @throws RevisionNotFound
     * @throws RevisionWithoutContent
     * @throws TypeIsMigrating
     * @throws UnexpectedRevision
     * @throws WriteInterrupted
     */
    public function __invoke(Type $type, ObjectId $id, RevisionNumber $number, TypeNames $types, Authorship $authorship, ?ExpectedRevision $expected): RestoredObject
    {
        $key = new ObjectKey($type->definition->name, $id);
        $own = new RestoreFindings();

        try {
            $itself = $this->fitting($type, $key, $number, $own);
        } catch (RevisionNotFound $refusal) {
            throw $this->objects->find($type, $id) === null ? ObjectNotFound::of($key->type, $id) : $refusal;
        }

        $deletion = $this->lookBack->last($type, $id);

        if ($deletion !== null && \count(new TypeNames(...$types, ...$deletion->types)) > \count($types)) {
            throw new WriteInterrupted();
        }

        $aftermath = $deletion === null ? DeletionAftermath::nothing() : ($this->lookBack)($key, $deletion);
        self::refuseTooMuch($id, $aftermath);
        $findings = new RestoreFindings();
        $fitting = $this->allFitting($id, $aftermath, $findings);
        $this->lock($key, $type, $itself, $fitting);
        $object = $this->objects->find($type, $id) ?? throw ObjectNotFound::of($key->type, $id);

        // Somebody deleted it after it was looked at.
        if ($object->content === null && $object->revision->value !== $deletion?->revision->value) {
            throw new WriteInterrupted();
        }

        $before = $object->revision;

        if ($object->content === null || $before->value !== $number->value) {
            foreach ($own as $finding) {
                $findings->add($finding);
            }

            if ($itself !== null) {
                $object->restore($itself, $authorship, $expected);
            }
        }

        self::refuse($findings);
        $left = [];
        $changed = $object->revision === $before ? [] : [ChangedObject::of($type, $object)];

        foreach ($fitting as [$change, $itsType, $revision, $targets]) {
            $other = $this->objects->find($itsType, $change->change->key->id);

            if ($other === null || $other->revision->value !== $change->change->revision->value) {
                throw new WriteInterrupted();
            }

            if ($targets === null || $other->content === null || $revision->content === null) {
                $other->restore($revision, $authorship);
            } else {
                $content = self::pointing($itsType, $other->content, $revision->content, $targets);

                if ($content === null) {
                    $left[] = new LeftObject($change->change->key, LeftReason::ChangedSince);

                    continue;
                }

                $other->change($content, $authorship);
            }

            $changed[] = ChangedObject::of($itsType, $other);
        }

        if ($changed !== []) {
            $this->save(new ChangedObjects(...$changed));
        }

        return new RestoredObject($object->revision, new LeftObjects(...$aftermath->left, ...$left));
    }

    /** @return RestoringRefused when the save met a value that somebody took at the same moment */
    public static function taken(ObjectKey $by, TakenValues $values): RestoringRefused
    {
        $findings = new RestoreFindings();

        foreach ($values as $value) {
            $findings->add(new RestoreFinding($by, $value->finding(), $value->holder));
        }

        return new RestoringRefused($findings);
    }

    /** @return ObjectContent|null the former content without the references it does not get back, and null when more than references went since, as in a migration */
    private static function pointing(Type $type, ObjectContent $present, ObjectContent $former, ObjectKeys $targets): ?ObjectContent
    {
        $fields = $type->definition->fields;
        $lost = ObjectReferences::in($fields, $former)->targets()->without(ObjectReferences::in($fields, $present)->targets());

        return ClearedReferences::in($fields, $former, $lost)->equals($present) ? ClearedReferences::in($fields, $former, $lost->without($targets)) : null;
    }

    /**
     * @return list<array{PastChange, Type, ObjectRevision, ObjectKeys|null}> the last ones are what it lost the references to, null when it was deleted
     *
     * @throws RestoringTooLarge
     * @throws TypeIsMigrating
     */
    private function allFitting(ObjectId $id, DeletionAftermath $aftermath, RestoreFindings $findings): array
    {
        $fitting = [];
        $values = 0;

        foreach ([...$aftermath->gone, ...$aftermath->cleared] as $one) {
            [$change, $targets] = $one instanceof LostReferences ? [$one->change, $one->targets] : [$one, null];
            $type = ($this->getType)($change->change->key->type);
            $type->refuseWhileMigrating();
            $revision = $this->fitting($type, $change->change->key, $change->before(), $findings);

            if ($revision !== null) {
                $fitting[] = [$change, $type, $revision, $targets];
                $values += $revision->content?->values->size() ?? 0;
            }

            if ($values > Deletion::MAX_VALUES) {
                throw self::tooLarge($id);
            }
        }

        return $fitting;
    }

    private function fitting(Type $type, ObjectKey $key, RevisionNumber $number, RestoreFindings $findings): ?ObjectRevision
    {
        try {
            $revision = ($this->fitRevision)($type, $key->id, $number, true);

            return $revision->content === null ? throw RevisionWithoutContent::of($number) : $revision;
        } catch (RevisionNotRestorable $refusal) {
            $findings->addReport($key, $refusal->findings);

            return null;
        }
    }

    /** @param list<array{PastChange, Type, ObjectRevision, ObjectKeys|null}> $fitting */
    private function lock(ObjectKey $key, Type $type, ?ObjectRevision $itself, array $fitting): void
    {
        $own = [$key];
        $targets = [self::targets($type, $itself)];

        foreach ($fitting as [$change, $itsType, $revision]) {
            $own[] = $change->change->key;
            $targets[] = self::targets($itsType, $revision);
        }

        ($this->lockObjects)(new ObjectKeys(), new ObjectKeys(...$own), new ObjectKeys()->with(...$targets));
    }

    private static function targets(Type $type, ?ObjectRevision $revision): ObjectKeys
    {
        return $revision?->content === null ? new ObjectKeys() : ObjectReferences::in($type->definition->fields, $revision->content)->targets();
    }

    /** @throws RestoringRefused */
    private function save(ChangedObjects $objects): void
    {
        $checked = $this->saveObjects->check($objects);
        $findings = new RestoreFindings();

        foreach ($objects as $one) {
            $findings->addReport(new ObjectKey($one->type->definition->name, $one->id), $checked->findings->of($one->type->definition->name, $one->id));
        }

        self::refuse($findings);

        foreach (($this->checkValues)($objects, $objects, new ObjectKeys()) as $conflict) {
            $findings->add(new RestoreFinding($conflict->key, $conflict->finding(), $conflict->value->holder));
        }

        self::refuse($findings);
        $this->saveObjects->save($checked, $objects);
    }

    /** @throws RestoringTooLarge */
    private static function refuseTooMuch(ObjectId $id, DeletionAftermath $aftermath): void
    {
        $bytes = array_sum(array_map(static fn(PastChange $one): int => $one->bytes ?? 0, $aftermath->gone))
            + array_sum(array_map(static fn(LostReferences $one): int => $one->change->bytes ?? 0, $aftermath->cleared));

        if ($bytes > self::MAX_BYTES || 1 + \count($aftermath->gone) + \count($aftermath->cleared) > Deletion::MAX_OBJECTS) {
            throw self::tooLarge($id);
        }
    }

    private static function tooLarge(ObjectId $id): RestoringTooLarge
    {
        return RestoringTooLarge::of($id, Deletion::MAX_OBJECTS, Deletion::MAX_VALUES, self::MAX_BYTES);
    }

    /** @throws RestoringRefused */
    private static function refuse(RestoreFindings $findings): void
    {
        if (\count($findings) > 0) {
            throw new RestoringRefused($findings);
        }
    }
}
