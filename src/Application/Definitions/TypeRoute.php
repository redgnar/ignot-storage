<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** What one type goes through until it is what the directory says. */
final readonly class TypeRoute
{
    /**
     * @param list<RouteStep> $steps none of a type that is new, which the order of all types decides about
     * @param Type $end what the type is then, also when the findings say that there is no way to it
     * @param bool $keepsLookups whether the type keeps some because no file says anything of them
     * @param bool $losesLookups whether some do not go with the fields any more
     */
    public function __construct(
        public WantedType $wanted,
        public array $steps,
        public Type $end,
        public bool $keepsLookups,
        public bool $losesLookups,
        public DefinitionFindings $findings,
    ) {}

    public function name(): TypeName
    {
        return $this->wanted->definition->name;
    }

    public function isNew(): bool
    {
        return $this->wanted->current === null;
    }
}
