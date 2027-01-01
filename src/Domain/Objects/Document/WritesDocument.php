<?php

declare(strict_types=1);

namespace App\Domain\Objects\Document;

use App\Domain\Objects\ObjectWrites;
use Ingot\Attribute\Constraints;

final readonly class WritesDocument
{
    /** @param list<WriteDocument> $writes */
    public function __construct(
        #[Constraints(minItems: 1, maxItems: ObjectWrites::MAX)]
        public array $writes,
    ) {}
}
