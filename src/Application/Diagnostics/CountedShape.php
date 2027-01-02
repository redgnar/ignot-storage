<?php

declare(strict_types=1);

namespace App\Application\Diagnostics;

use App\Application\Diagnostics\Shape\ListShape;

/** What all workers counted of one shape of late. All times are in seconds. */
final readonly class CountedShape
{
    /** @param float $typical the geometric mean, which a few very slow ones hardly move, 0 when there is no call */
    public function __construct(
        public ListShape $shape,
        public int $calls,
        public float $total,
        public float $longest,
        public float $typical,
        public \DateTimeImmutable $last,
    ) {}
}
