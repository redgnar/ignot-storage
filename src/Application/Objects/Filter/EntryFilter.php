<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Domain\Types\Field\ListField;

/** Asks whether a list has an entry that meets a condition. */
final readonly class EntryFilter implements ObjectFilter
{
    /** @param bool $some false for objects without any such entry */
    public function __construct(public ListField $list, public ObjectFilter $condition, public bool $some) {}
}
