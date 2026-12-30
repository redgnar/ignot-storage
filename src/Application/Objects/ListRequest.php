<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\Selection\Selection;
use App\Domain\Types\Field\Fields;

/** What was asked of a list, in the fields of its type. */
final readonly class ListRequest
{
    public function __construct(public Selection $shown, public ?ObjectFilter $filter, public ObjectSort $sort, public ?PagePosition $after) {}

    /** The next cursor is made of the sorted field, so it is read even when it is not shown. */
    public function fieldsToRead(): Fields
    {
        $read = [];

        foreach ($this->shown->fieldsToRead() as $field) {
            $read[$field->name->value] = $field;
        }

        $sorted = $this->sort->field->part ?? $this->sort->field->field ?? null;

        if ($sorted !== null) {
            $read[$sorted->name->value] = $sorted;
        }

        return new Fields(...array_values($read));
    }
}
