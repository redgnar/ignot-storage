<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Type;

/** One thing that is done to a type, and what the type is afterwards. */
final readonly class RouteStep
{
    /** @param DefinitionPath $file the one that asks for it */
    public function __construct(public PlanStep $step, public Type $after, public DefinitionPath $file) {}

    /** Whether nobody writes the objects of the type meanwhile. */
    public function closesTheType(): bool
    {
        return !$this->step instanceof ChangeTypeStep;
    }
}
