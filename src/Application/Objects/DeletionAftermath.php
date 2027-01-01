<?php

declare(strict_types=1);

namespace App\Application\Objects;

/** What is still to be undone of a deletion. */
final readonly class DeletionAftermath
{
    /**
     * @param list<PastChange> $gone what can come back, each after what it depends on
     * @param list<LostReferences> $cleared
     * @param LeftObjects $left what cannot be undone
     */
    public function __construct(public array $gone, public array $cleared, public LeftObjects $left) {}

    public static function nothing(): self
    {
        return new self([], [], new LeftObjects());
    }

    /** When nobody undoes it. */
    public function asLeft(): LeftObjects
    {
        return new LeftObjects(
            ...array_map(static fn(PastChange $one): LeftObject => new LeftObject($one->change->key, LeftReason::NotAsked), $this->gone),
            ...array_map(static fn(LostReferences $one): LeftObject => new LeftObject($one->change->change->key, LeftReason::ReferenceNotAsked), $this->cleared),
            ...$this->left,
        );
    }
}
