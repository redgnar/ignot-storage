<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Port\ValueHolders;
use App\Domain\Objects\ChangedObjects;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectKey;
use App\Domain\Objects\ObjectKeys;
use App\Domain\Types\Type;

/** Finds the unique values that objects saved together cannot have. An index compares with every single one, so what one gives up is free for those after it only. */
final readonly class CheckValues
{
    public function __construct(private ValueHolders $holders) {}

    /**
     * @param ChangedObjects $inOrder all of them, as they will be saved
     * @param ChangedObjects $written those that have a new content
     * @param ObjectKeys $gone those that are deleted
     */
    public function __invoke(ChangedObjects $inOrder, ChangedObjects $written, ObjectKeys $gone): ValueConflicts
    {
        $types = $contents = $conflicts = [];

        foreach ($written as $one) {
            $name = $one->type->definition->name->value;
            $types[$name] = $one->type;
            $contents[$name][$one->id->value] = $one->object()->content ?? throw new \LogicException('A deleted object takes no values.');
        }

        foreach ($types as $name => $type) {
            $ids = [];

            foreach ($inOrder as $one) {
                if ($one->type->definition->name->value === $name) {
                    $ids[] = $one->id;
                }
            }

            array_push($conflicts, ...$this->ofType($type, $ids, $contents[$name], $gone));
        }

        return new ValueConflicts(...$conflicts);
    }

    /**
     * @param list<ObjectId> $inOrder
     * @param array<string, ObjectContent> $contents by the ids
     *
     * @return list<ValueConflict>
     */
    private function ofType(Type $type, array $inOrder, array $contents, ObjectKeys $gone): array
    {
        $name = $type->definition->name;
        $checks = $this->holders->checks($type);
        $saved = $taken = $conflicts = [];

        foreach ($inOrder as $id) {
            $content = $contents[$id->value] ?? null;

            if ($content === null) {
                // One that only loses a reference keeps everything else.
                if ($gone->has($name, $id)) {
                    $saved[$id->value] = true;
                }

                continue;
            }

            foreach ($checks as $number => $check) {
                $values = $check->valuesOf($content);

                if ($values === null) {
                    continue;
                }

                $holder = $taken[$number][$values] ?? null;
                $state = HolderState::WantsItToo;

                if ($holder === null) {
                    $holder = $this->holders->holder($type, $id, $content, $check->fields);

                    // One that was saved before has other values now, or it would be among the taken ones.
                    if ($holder === null || isset($saved[$holder->value])) {
                        $taken[$number][$values] = $id;

                        continue;
                    }

                    $next = $contents[$holder->value] ?? null;
                    $state = match (true) {
                        $next !== null && $check->valuesOf($next) === $values => HolderState::WantsItToo,
                        $next !== null, $gone->has($name, $holder) => HolderState::GivesItUpLater,
                        default => HolderState::KeepsIt,
                    };
                }

                $conflicts[] = new ValueConflict(new ObjectKey($name, $id), new TakenValue($check, $holder), $state);
            }

            $saved[$id->value] = true;
        }

        return $conflicts;
    }
}
