<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ReferenceTargets;
use App\Domain\Objects\ChangedObject;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Objects\ObjectReference;
use App\Domain\Objects\ObjectReferences;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

final readonly class CheckReferences
{
    public function __construct(private ReferenceTargets $targets, private LockingOrder $order) {}

    /**
     * Belongs in the transaction of the write: what the objects point at stays there until its end. They may point at
     * themselves and at each other, also when they are new.
     *
     * @param ObjectKeys $gone what will not be there any more when they are saved
     *
     * @return ObjectFindings at their places in each content
     */
    public function __invoke(ChangedObjects $objects, ObjectKeys $gone = new ObjectKeys()): ObjectFindings
    {
        $there = $objects->keys();
        $targets = [];

        foreach ($objects as $one) {
            $targets[] = self::references($one)->targets();
        }

        $wanted = new ObjectKeys()->with(...$targets)->without($there)->without($gone);

        foreach ($this->order->of($wanted->types()) as $name) {
            $there = $there->with(ObjectKeys::ofType($name, $this->targets->hold($name, $wanted->idsOf($name))));
        }

        $findings = [];

        foreach ($objects as $one) {
            $missing = [];
            $references = iterator_to_array(self::references($one), false);
            usort($references, static fn(ObjectReference $one, ObjectReference $other): int => $one->to->value <=> $other->to->value);

            foreach ($references as $reference) {
                if (!$there->has($reference->to, $reference->id)) {
                    $missing[] = new MappingError($reference->at, 'object.no_such_target', \sprintf('There is no object of the type "%s" with this id.', $reference->to->value), $reference->id->value);
                }
            }

            $findings[] = new ObjectFinding(new ObjectKey($one->type->definition->name, $one->id), ErrorReport::of(...$missing));
        }

        return new ObjectFindings(...$findings);
    }

    private static function references(ChangedObject $one): ObjectReferences
    {
        return ObjectReferences::in($one->type->definition->fields, $one->object()->content ?? throw new \LogicException('A deletion points at nothing.'));
    }
}
