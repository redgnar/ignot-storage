<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Port\ObjectSnapshot;
use App\Application\Objects\Selection\Selection;
use App\Domain\Files\FileId;
use App\Domain\Files\FileIds;
use App\Domain\Files\ObjectFiles;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectIds;
use App\Domain\Objects\ObjectReferences;
use App\Domain\Types\Field\Fields;

/** Reads what a selection opens level by level, all objects of a type on a level at once. */
final readonly class OpenedObjects
{
    /** How many dependent objects each owner shows. */
    public const int DEPENDENTS = 20;

    public function __construct(private ObjectSnapshot $snapshot, private OpeningBudget $budget = new OpeningBudget()) {}

    /**
     * @throws QueryNotValid
     * @throws ReadInterrupted
     */
    public function addTo(ShownObject ...$level): void
    {
        while ($level !== []) {
            $this->addFiles($level);
            $level = [...$this->openReferences($level), ...$this->addDependents($level)];
        }
    }

    /** @param array<ShownObject> $level */
    private function addFiles(array $level): void
    {
        $wanted = [];

        foreach ($level as $shown) {
            if (!$shown->selection->fields->haveFacts()) {
                continue;
            }

            foreach (ObjectFiles::in($shown->view->fields, $shown->view->content) as $file) {
                if ($shown->selection->fields->factsAt($file->at) !== null) {
                    $wanted[$shown->selection->type->definition->name->value][] = [$shown, $file];
                    $this->budget->count(1);
                }
            }
        }

        foreach ($wanted as $named) {
            $files = $this->snapshot->files($named[0][0]->selection->type, new FileIds(...array_map(static fn(array $one): FileId => $one[1]->id, $named)));

            foreach ($named as [$shown, $file]) {
                $shown->addFiles($files);
                $facts = $shown->factsAt($file->at, $file->id) ?? [];
                $this->budget->weigh(\count($facts), \strlen(json_encode($facts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
            }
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
                    $this->budget->count(1);
                }
            }
        }

        $opened = [];

        foreach ($wanted as $references) {
            $views = $this->snapshot->read(ObjectQuery::named(
                $references[0][2]->visible,
                self::fields(...array_map(static fn(array $one): Selection => $one[2], $references)),
                new ObjectIds(...array_map(static fn(array $one) => $one[1]->id, $references)),
            ))->byId();

            $sizes = [];

            foreach ($references as [$shown, $reference, $selection]) {
                if (isset($views[$reference->id->value])) {
                    $opened[] = $target = new ShownObject($views[$reference->id->value], $selection, $shown);
                    $size = $sizes[spl_object_id($selection)][$reference->id->value] ??= new ShownSize($target);
                    $this->budget->weigh($size->values, $size->bytes);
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
            $visible = $owners[0][1]->visible;
            $type = $visible->type;
            $dependents = $this->snapshot->firstDependents($visible, new ObjectIds(...array_map(static fn(array $one): ObjectId => $one[0]->view->id, $owners)), self::DEPENDENTS + 1);
            $ids = [];

            foreach ($owners as [$shown]) {
                $found = $dependents->of($shown->view->id)->first(self::DEPENDENTS);
                $this->budget->count(\count($found));
                array_push($ids, ...$found);
            }

            $views = $ids === [] ? [] : $this->snapshot->read(ObjectQuery::named($visible, self::fields(...array_map(static fn(array $one): Selection => $one[1], $owners)), new ObjectIds(...$ids)))->byId();

            foreach ($owners as [$shown, $selection]) {
                $found = $dependents->of($shown->view->id);
                $objects = [];
                $last = null;

                foreach ($found->first(self::DEPENDENTS) as $id) {
                    $last = $views[$id->value];

                    if ($shown->comesFrom($type, $id)) {
                        $objects[] = $id;
                    } else {
                        $added[] = $objects[] = $object = new ShownObject($last, $selection, $shown);
                        $size = new ShownSize($object);
                        $this->budget->weigh($size->values, $size->bytes);
                    }
                }

                $shown->addDependents($type, new ShownDependents($last !== null && \count($found) > self::DEPENDENTS ? PageCursor::write(new ObjectSort(), $last, $type->version->major) : null, ...$objects));
            }
        }

        return $added;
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
            foreach ($selection->fieldsToRead() as $field) {
                $fields[$field->name->value] = $field;
            }
        }

        return new Fields(...array_values($fields));
    }
}
