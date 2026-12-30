<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Selection\Selection;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Field\Fields;

/** Reads what a selection opens level by level, all objects of a type on a level at once. */
final class OpenedObjects
{
    /** Counted as often as they are shown. */
    public const int MAX = 10_000;

    /** An object is read once and written as often as it is shown, with its empty fields. */
    public const int MAX_VALUES = 100_000;

    public const int MAX_BYTES = 10_000_000;

    /** How many dependent objects each owner shows. */
    public const int DEPENDENTS = 20;

    private int $count = 0;

    private int $values = 0;

    private int $bytes = 0;

    public function __construct(private readonly ObjectSnapshot $snapshot) {}

    /**
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function addTo(ShownObject ...$level): void
    {
        while ($level !== []) {
            $level = [...$this->openReferences($level), ...$this->addDependents($level)];
        }
    }

    /**
     * @param array<ShownObject> $level
     *
     * @return list<ShownObject> the opened ones
     */
    private function openReferences(array $level): array
    {
        $wanted = [];

        foreach ($level as $shown) {
            if (!$shown->selection->fields->openAny()) {
                continue;
            }

            foreach (ObjectReferences::in($shown->view->fields, $shown->view->content) as $reference) {
                $selection = $shown->selection->fields->openedAt($reference->at);

                if ($selection !== null && !$shown->comesFrom($selection->type, $reference->id)) {
                    $wanted[$reference->to->value][] = [$shown, $reference, $selection];
                    $this->count(1);
                }
            }
        }

        $opened = [];

        foreach ($wanted as $references) {
            $views = $this->snapshot->objects(
                $references[0][2]->type,
                self::fields(...array_map(static fn(array $one): Selection => $one[2], $references)),
                new ObjectIds(...array_map(static fn(array $one) => $one[1]->id, $references)),
            )->byId();

            $sizes = [];

            foreach ($references as [$shown, $reference, $selection]) {
                if (isset($views[$reference->id->value])) {
                    $opened[] = $target = new ShownObject($views[$reference->id->value], $selection, $shown);
                    $this->weigh($sizes[spl_object_id($selection)][$reference->id->value] ??= new ShownSize($target));
                    $shown->open($reference->at, $target);
                }
            }
        }

        return $opened;
    }

    /**
     * @param array<ShownObject> $level
     *
     * @return list<ShownObject> the dependent ones
     */
    private function addDependents(array $level): array
    {
        $wanted = [];

        foreach ($level as $shown) {
            foreach ($shown->selection->dependents as $selection) {
                $wanted[$selection->type->definition->name->value][] = [$shown, $selection];
            }
        }

        $added = [];

        foreach ($wanted as $owners) {
            $type = $owners[0][1]->type;
            $first = [];
            $ids = [];

            foreach ($this->snapshot->firstDependents($type, new ObjectIds(...array_map(static fn(array $one): ObjectId => $one[0]->view->id, $owners)), self::DEPENDENTS + 1) as $owner => $found) {
                $first[$owner->value] = $found;
                array_push($ids, ...$found->first(self::DEPENDENTS));
            }

            // Before any of them is read.
            foreach ($owners as [$shown]) {
                $this->count(min(self::DEPENDENTS, \count($first[$shown->view->id->value] ?? [])));
            }

            $views = $ids === [] ? [] : $this->snapshot->objects($type, self::fields(...array_map(static fn(array $one): Selection => $one[1], $owners)), new ObjectIds(...$ids))->byId();

            foreach ($owners as [$shown, $selection]) {
                $found = $first[$shown->view->id->value] ?? new ObjectIds();
                $objects = [];
                $last = null;

                foreach ($found->first(self::DEPENDENTS) as $id) {
                    $last = $views[$id->value];

                    if ($shown->comesFrom($type, $id)) {
                        $objects[] = $id;
                    } else {
                        $added[] = $objects[] = $object = new ShownObject($last, $selection, $shown);
                        $this->weigh(new ShownSize($object));
                    }
                }

                $shown->addDependents($type, new ShownDependents($last !== null && \count($found) > self::DEPENDENTS ? PageCursor::write(new ObjectSort(), $last) : null, ...$objects));
            }
        }

        return $added;
    }

    /** @throws QueryNotValid */
    private function count(int $more): void
    {
        if (($this->count += $more) > self::MAX) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_many_objects', \sprintf('More than %d objects would be opened. Ask for fewer objects, or open less of them.', self::MAX)));
        }
    }

    /** @throws QueryNotValid */
    private function weigh(ShownSize $size): void
    {
        if (($this->values += $size->values) > self::MAX_VALUES) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_many_values', \sprintf('What is opened would show more than %d values. Ask for fewer objects, or open less of them.', self::MAX_VALUES)));
        }

        if (($this->bytes += $size->bytes) > self::MAX_BYTES) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_large', \sprintf('What is opened would take more than %d MB. Ask for fewer objects, or open less of them.', intdiv(self::MAX_BYTES, 1_000_000))));
        }
    }

    /** What all of the selections need of the same type. */
    private static function fields(Selection ...$selections): Fields
    {
        $fields = [];
        $different = [];

        foreach ($selections as $selection) {
            $different[spl_object_id($selection)] = $selection;
        }

        foreach ($different as $selection) {
            foreach ($selection->read() as $field) {
                $fields[$field->name->value] = $field;
            }
        }

        return new Fields(...array_values($fields));
    }
}
