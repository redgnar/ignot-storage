<?php

declare(strict_types=1);

namespace App\Application\Metrics;

use App\Domain\Types\TypeName;

final readonly class MeasuredRequest
{
    /**
     * @param TypeName|null $type null when the address names none, or none that whoever asked may know of
     * @param int|null $objects in its page, or changed by it, null when it has to do with neither
     * @param MeasuredWrite|null $write null when it wrote no objects
     * @param MeasuredList|null $list null when it read none
     */
    public function __construct(
        public RouteName $route,
        public ?TypeName $type,
        public int $status,
        public float $seconds,
        public int $queries,
        public float $secondsInDatabase,
        public ?int $objects,
        public ?MeasuredWrite $write,
        public ?MeasuredList $list = null,
    ) {}
}
