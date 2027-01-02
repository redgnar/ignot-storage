<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleType;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ChangesNotContinued;
use App\Application\Objects\Exception\QueryNotValid;
use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\Exception\TypeChangedMeanwhile;
use App\Application\Objects\Filter\IdFilter;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\StoreMarks;
use App\Application\Objects\Selection\Selection;
use App\Application\Objects\Selection\SelectionParser;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\StoreMark;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

final readonly class ListChanges
{
    public function __construct(private VisibleTypes $types, private StoreMarks $marks, private ChangeReader $changes, private SelectionParser $selections, private ReadSelection $read) {}

    /**
     * @param string $select what to show of the objects that changed, empty for nothing
     *
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ChangesNotReadable
     * @throws ChangesNotContinued
     * @throws QueryNotValid
     * @throws TypeChangedMeanwhile
     * @throws ReadInterrupted
     */
    public function __invoke(Reader $reader, TypeName $typeName, PageSize $size, ?ChangePosition $after, string $select = ''): ChangePage
    {
        try {
            return $this->attempt($reader, $typeName, $size, $after, $select);
        } catch (TypeChangedMeanwhile) {
            // The new version is there already, and the next change is far away.
            return $this->attempt($reader, $typeName, $size, $after, $select);
        }
    }

    /**
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ChangesNotReadable
     * @throws ChangesNotContinued
     * @throws QueryNotValid
     * @throws TypeChangedMeanwhile
     * @throws ReadInterrupted
     */
    private function attempt(Reader $reader, TypeName $typeName, PageSize $size, ?ChangePosition $after, string $select): ChangePage
    {
        // What is told last is asked first: if it changes in between, the next request is refused.
        $visible = $this->types->withChanges($reader, $typeName);
        $type = $visible->type;
        $mark = $this->marks->current();

        if ($after !== null) {
            $this->check($type, $mark, $after);
        }

        // Only now: a selection of before a migration would be refused, and say nothing of having to begin again.
        $selection = $select === '' ? null : $this->selections->parse($reader, $select, $visible);

        $found = $this->changes->list($type, $size, $after?->number);
        $page = $found->first($size);
        $last = $page->last()->number ?? $after?->number;

        return new ChangePage($page, $last === null ? null : new ChangePosition($mark, $type->version->major, $last), \count($found) > \count($page), $selection === null ? null : $this->objects($visible, $selection, $page));
    }

    /**
     * A list by their ids, with the limits of one.
     *
     * @throws QueryNotValid
     * @throws TypeChangedMeanwhile
     * @throws ReadInterrupted
     */
    private function objects(VisibleType $type, Selection $selection, ObjectChanges $changes): ShownObjects
    {
        $ids = $changes->ids();

        return \count($ids) === 0
            ? new ShownObjects(false)
            : ($this->read)(ObjectQuery::page($type, $selection->fieldsToRead(), new IdFilter($ids, true), new ObjectSort(), new PageSize(\count($ids)), null), $selection);
    }

    /** @throws ChangesNotContinued */
    private function check(Type $type, ?StoreMark $mark, ChangePosition $after): void
    {
        $name = $type->definition->name;

        if ($mark === null ? $after->mark !== null : !$mark->equals($after->mark)) {
            throw ChangesNotContinued::otherStore();
        }

        if ($after->version !== null && $after->version->value !== $type->version->major->value) {
            throw ChangesNotContinued::otherVersion($name, $after->version, $type->version->major);
        }

        $newest = $this->changes->newest($type);

        // An empty answer would hide the changes that will get the numbers up to this one.
        if ($newest === null || $newest->value < $after->number->value) {
            throw ChangesNotContinued::notReached($name, $after->number, $newest);
        }
    }
}
