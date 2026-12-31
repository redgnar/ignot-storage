<?php

declare(strict_types=1);

namespace App\Domain\Migrations\Document;

use App\Domain\Migrations\Steps;
use Ingot\Attribute\Constraints;
use Ingot\Attribute\Name as Key;

/** A migration as it was sent, without the definition, which has a reader of its own. */
final readonly class StepsDocument
{
    /** @param list<StepDocument> $steps */
    public function __construct(
        #[Constraints(maxItems: Steps::MAX)]
        public array $steps,
        #[Key('dry_run')]
        public bool $dryRun = false,
    ) {}
}
