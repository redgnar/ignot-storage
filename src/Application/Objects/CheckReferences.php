<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ReferenceTargets;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReference;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Type;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;

final readonly class CheckReferences
{
    public function __construct(private ReferenceTargets $targets) {}

    /** Belongs in the transaction of the write: what the object points at stays there until its end. */
    public function __invoke(Type $type, ObjectId $id, ObjectContent $content): ErrorReport
    {
        $wanted = [];

        foreach (ObjectReferences::in($type->definition->fields, $content) as $reference) {
            // An object may point at itself, also when it is new.
            if ($reference->id->value !== $id->value || $reference->to->value !== $type->definition->name->value) {
                $wanted[$reference->to->value][] = $reference;
            }
        }

        // One order for every write, so that two of them cannot wait for each other.
        ksort($wanted, \SORT_STRING);
        $findings = [];

        foreach ($wanted as $references) {
            $there = $this->targets->hold($references[0]->to, new ObjectIds(...array_map(static fn(ObjectReference $reference): ObjectId => $reference->id, $references)));

            foreach ($references as $reference) {
                if (!$there->has($reference->id)) {
                    $findings[] = new MappingError($reference->at, 'object.no_such_target', \sprintf('There is no object of the type "%s" with this id.', $reference->to->value), $reference->id->value);
                }
            }
        }

        return ErrorReport::of(...\array_slice($findings, 0, ObjectContentParser::MAX_FINDINGS));
    }
}
