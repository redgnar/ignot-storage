<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ReferenceTargets;
use App\Application\Types\GetType;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectRepository;

/** Locks the objects several writes are about, before any of them is read. */
final readonly class LockObjects
{
    public function __construct(private GetType $getType, private ObjectRepository $objects, private ReferenceTargets $targets, private LockingOrder $order) {}

    /** @param ObjectKeys $targets what will be pointed at */
    public function __invoke(ObjectKeys $toDelete, ObjectKeys $toChange, ObjectKeys $targets = new ObjectKeys()): void
    {
        $own = $toDelete->with($toChange);
        $all = $own->with($targets);

        foreach ($this->order->of($all->types()) as $name) {
            if (\count($own->idsOf($name)) > 0) {
                // Together, in the order of the ids: the targets after the others could want an object below those that are locked.
                $this->objects->lock(($this->getType)($name), $all->idsOf($name), \count($toDelete->idsOf($name)) > 0);
            } else {
                $this->targets->hold($name, $targets->idsOf($name));
            }
        }
    }
}
