<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Selection\SelectedField;
use App\Application\Objects\Selection\SelectedFields;
use App\Application\Objects\Selection\Selection;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Value\ReferenceValue;

/** Reads what a selection opens level by level, all objects of a type on a level at once. */
final class OpenedObjects
{
    /** Counted as often as they are shown. */
    public const int MAX = 10_000;

    /** An object is read once and written as often as it is shown. */
    public const int MAX_BYTES = 10_000_000;

    /** How many dependent objects each owner shows. */
    public const int DEPENDENTS = 20;

    private int $count = 0;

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

            $sizes = array_map(self::size(...), $views);

            foreach ($references as [$shown, $reference, $selection]) {
                if (isset($views[$reference->id->value])) {
                    $this->weigh($sizes[$reference->id->value]);
                    $opened[] = $target = new ShownObject($views[$reference->id->value], $selection, $shown);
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
            $field = $type->definition->fields->owner() ?? throw new \LogicException('Its objects depend on nothing.');
            $views = [];
            $sizes = [];

            foreach ($this->snapshot->firstDependents(
                $type,
                self::fields(new Selection($type, new SelectedFields(new SelectedField($field))), ...array_map(static fn(array $one): Selection => $one[1], $owners)),
                new ObjectIds(...array_map(static fn(array $one) => $one[0]->view->id, $owners)),
                self::DEPENDENTS + 1,
            ) as $view) {
                $owner = $view->content->valueOf($field->name);
                $views[$owner instanceof ReferenceValue ? $owner->id->value : ''][] = $view;
                $sizes[$view->id->value] = self::size($view);
            }

            foreach ($owners as [$shown, $selection]) {
                $all = $views[$shown->view->id->value] ?? [];
                $first = \array_slice($all, 0, self::DEPENDENTS);
                $objects = [];

                foreach ($first as $view) {
                    $this->weigh($sizes[$view->id->value]);
                    $objects[] = $object = $shown->comesFrom($type, $view->id) ? $view->id : new ShownObject($view, $selection, $shown);

                    if ($object instanceof ShownObject) {
                        $added[] = $object;
                    }
                }

                $this->count(\count($first));
                $shown->addDependents($type, new ShownDependents($first !== $all ? PageCursor::write(new ObjectSort(), $first[self::DEPENDENTS - 1]) : null, ...$objects));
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
    private function weigh(int $bytes): void
    {
        if (($this->bytes += $bytes) > self::MAX_BYTES) {
            throw new QueryNotValid(new QueryFinding('select', 'query.too_large', \sprintf('What is opened would take more than %d MB. Ask for fewer objects, or open less of them.', intdiv(self::MAX_BYTES, 1_000_000))));
        }
    }

    private static function size(ObjectView $view): int
    {
        return \strlen($view->content->toJson());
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
