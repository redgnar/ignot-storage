<?php

declare(strict_types=1);

namespace App\Application\Metrics;

use App\Application\Objects\ObjectQuery;

/** A page of objects that was read, or took too long. */
final readonly class MeasuredList
{
    /** @param float $seconds for the page itself, without what it opens of other objects */
    public function __construct(public ObjectQuery $query, public float $seconds) {}
}
