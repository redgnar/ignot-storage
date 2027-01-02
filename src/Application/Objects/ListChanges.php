<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Access\Exception\AccessTokenRefused;
use App\Application\Access\Exception\ChangesNotReadable;
use App\Application\Access\Exception\TokenForOneFile;
use App\Application\Access\Exception\TypeNotReadable;
use App\Application\Access\Reader;
use App\Application\Access\VisibleTypes;
use App\Application\Objects\Exception\ChangesNotContinued;
use App\Application\Objects\Port\ChangeReader;
use App\Application\Objects\Port\StoreMarks;
use App\Application\PageSize;
use App\Application\Types\Exception\TypeNotFound;
use App\Domain\Objects\StoreMark;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

final readonly class ListChanges
{
    public function __construct(private VisibleTypes $types, private StoreMarks $marks, private ChangeReader $changes) {}

    /**
     * @throws TypeNotFound
     * @throws TypeNotReadable
     * @throws TokenForOneFile
     * @throws AccessTokenRefused
     * @throws ChangesNotReadable
     * @throws ChangesNotContinued
     */
    public function __invoke(Reader $reader, TypeName $typeName, PageSize $size, ?ChangePosition $after): ChangePage
    {
        // What is told last is asked first: if it changes in between, the next request is refused.
        $type = $this->types->withChanges($reader, $typeName);
        $mark = $this->marks->current();

        if ($after !== null) {
            $this->check($type, $mark, $after);
        }

        $found = $this->changes->list($type, $size, $after?->number);
        $page = $found->first($size);
        $last = $page->last()->number ?? $after?->number;

        return new ChangePage($page, $last === null ? null : new ChangePosition($mark, $type->version->major, $last), \count($found) > \count($page));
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
