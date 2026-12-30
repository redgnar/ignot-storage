<?php

declare(strict_types=1);

namespace App\Application\Objects;

use App\Application\Objects\Filter\ObjectFilter;
use App\Domain\Types\Field\Fields;

/** What was asked of a list, in the fields of its type. */
final readonly class ListRequest
{
    public function __construct(public Fields $shown, public ?ObjectFilter $filter, public ObjectSort $sort, public ?PagePosition $after) {}

    /** The next cursor is made of the sorted field, so it is read even when it is not shown. */
    public function read(): Fields
    {
        $read = [];

        foreach ($this->shown as $field) {
            $read[$field->name->value] = $field;
        }

        $sorted = $this->sort->field->structure ?? $this->sort->field->field ?? null;

        if ($sorted !== null) {
            $read[$sorted->name->value] = $sorted;
        }

        return new Fields(...array_values($read));
    }
}
