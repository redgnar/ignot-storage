<?php

declare(strict_types=1);

namespace App\Application\Objects\Filter;

use App\Domain\Objects\ObjectIds;

/** Asks whether an object is one of these. */
final readonly class IdFilter implements ObjectFilter
{
    /** @param bool $among false for every other object */
    public function __construct(public ObjectIds $ids, public bool $among) {}
}
