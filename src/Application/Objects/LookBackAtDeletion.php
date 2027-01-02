<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\VisibleType;
use App\Application\Objects\Exception\DeletionNotKnown;
use App\Application\Objects\Exception\RevisionNotRestorable;
use App\Application\Objects\Port\DeletionMemory;
use App\Application\Objects\Port\ObjectReader;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Types\GetType;
use App\Domain\Objects\ClearedReferences;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Type;

/** What the last deletion of an object did to others, and what became of them since. */
final readonly class LookBackAtDeletion
{
    public function __construct(private GetType $getType, private DeletionMemory $memory, private RevisionReader $revisions, private FitRevision $fitRevision, private ObjectReader $objects) {}

    /**
     * @return PastDeletion|null null when the object was never deleted
     *
     * @throws DeletionNotKnown
     */
    public function last(Type $type, ObjectId $id): ?PastDeletion
    {
        $revision = $this->revisions->lastDeletion($type, $id);

        if ($revision === null) {
            return null;
        }

        $past = $this->memory->last($type, $id);

        return $past?->revision->value === $revision->value ? $past : throw DeletionNotKnown::of($id);
    }

    /** @param ObjectKey $restored the object that is there again, with which the deletion need not have begun */
    public function __invoke(ObjectKey $restored, PastDeletion $deletion): DeletionAftermath
    {
        $dependents = $cleared = [];

        foreach ($this->memory->changes($deletion) as $one) {
            $owner = $one->change->owner;

            if (!$one->change->isDeleted) {
                $cleared[] = $one;
            } elseif ($owner !== null) {
                $dependents[$owner->type->value][$owner->id->value][] = $one;
            }
        }

        $gone = $left = [];
        $all = $there = [$restored];
        /** @var list<array{PastChange, bool}> $next each with whether its owner is there */
        $next = self::below($dependents, $restored, true);

        while ($next !== []) {
            [$one, $hasOwner] = array_shift($next);
            $key = $one->change->key;
            $reason = match (true) {
                !$one->isGone => null,
                $one->isErased => LeftReason::Erased,
                !$one->isUntouched() => LeftReason::ChangedSince,
                $one->bytes === null => LeftReason::NothingKept,
                !$hasOwner => LeftReason::WithoutOwner,
                default => null,
            };
            $all[] = $key;

            if ($reason !== null) {
                $left[] = new LeftObject($key, $reason);
            } else {
                $there[] = $key;

                if ($one->isGone) {
                    $gone[] = $one;
                }
            }

            array_push($next, ...self::below($dependents, $key, $reason === null));
        }

        [$references, $others] = $this->references($cleared, new ObjectKeys(...$all), new ObjectKeys(...$there));

        return new DeletionAftermath($gone, $references, new LeftObjects(...$left, ...$others));
    }

    /**
     * @param array<string, array<string, list<PastChange>>> $dependents by the type and the id of their owner
     *
     * @return list<array{PastChange, bool}>
     */
    private static function below(array $dependents, ObjectKey $owner, bool $isThere): array
    {
        return array_map(static fn(PastChange $one): array => [$one, $isThere], $dependents[$owner->type->value][$owner->id->value] ?? []);
    }

    /**
     * @param list<PastChange> $cleared
     *
     * @return array{list<LostReferences>, list<LeftObject>}
     */
    private function references(array $cleared, ObjectKeys $all, ObjectKeys $there): array
    {
        $references = $left = [];

        foreach ($cleared as $one) {
            $key = $one->change->key;

            if ($one->bytes === null) {
                $left[] = new LeftObject($key, match (true) {
                    $one->isErased => LeftReason::Erased,
                    $one->isUntouched() => LeftReason::NothingKept,
                    default => LeftReason::ChangedSince,
                });

                continue;
            }

            $type = ($this->getType)($key->type);
            $lost = self::both($this->targets($type, $key->id, $one->before())->without($this->targets($type, $key->id, $one->change->revision)), $all);

            if ($one->isUntouched()) {
                $targets = self::both($lost, $there);

                if (\count($targets) > 0 && $this->isMigrated($type, $one)) {
                    $left[] = new LeftObject($key, LeftReason::ChangedSince);

                    continue;
                }

                if (\count($targets) < \count($lost)) {
                    $left[] = new LeftObject($key, LeftReason::TargetNotBack);
                }

                if (\count($targets) > 0) {
                    $references[] = new LostReferences($one, $targets);
                }
            } elseif (\count($lost->without($this->targets($type, $key->id, $one->now))) > 0) {
                $left[] = new LeftObject($key, LeftReason::ChangedSince);
            }
        }

        return [$references, $left];
    }

    /** Whether a migration made more of the object than references that are not there. */
    private function isMigrated(Type $type, PastChange $one): bool
    {
        $id = $one->change->key->id;
        $everything = VisibleType::everything($type);

        if ($this->revisions->find($everything, $id, $one->change->revision)?->major->value === $type->version->major->value) {
            return false;
        }

        $now = $this->objects->read(ObjectQuery::one($everything, $id))->last()?->content;

        try {
            $former = ($this->fitRevision)($type, $id, $one->before(), false)->content;
        } catch (RevisionNotRestorable) {
            return true;
        }

        if ($former === null || $now === null) {
            return true;
        }

        $fields = $type->definition->fields;
        $lost = ObjectReferences::in($fields, $former)->targets()->without(ObjectReferences::in($fields, $now)->targets());

        return !ClearedReferences::in($fields, $former, $lost)->equals($now);
    }

    private function targets(Type $type, ObjectId $id, RevisionNumber $number): ObjectKeys
    {
        $seen = $this->revisions->find(VisibleType::everything($type), $id, $number);

        return $seen?->fields === null || $seen->revision->content === null ? new ObjectKeys() : ObjectReferences::in($seen->fields, $seen->revision->content)->targets();
    }

    private static function both(ObjectKeys $one, ObjectKeys $other): ObjectKeys
    {
        return $one->without($one->without($other));
    }
}
