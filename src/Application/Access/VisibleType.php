<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Types\TypeNames;
use App\Domain\Access\TypeRule;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** What somebody sees of a type. The whole type is not in it, so nothing that is given one can show more by mistake. */
final readonly class VisibleType
{
    /**
     * @param Type $type with the fields they see only: a hidden one is not there, and a MaskedField stands for a masked one
     * @param ObjectFilter|null $rows the condition every visible object meets, null when all of them are
     * @param TypeNames|null $known the types that exist for who reads, null when all of them do
     */
    private function __construct(public Type $type, public ?ObjectFilter $rows, public ?TypeNames $known) {}

    /**
     * @param Type $type the whole one
     *
     * @return self|null null when nothing of it is shown
     */
    public static function by(TypeRule $rule, Type $type, ?ObjectFilter $rows, TypeNames $known): ?self
    {
        $shown = $rule->shown($type->definition->fields);

        return $shown === null ? null : new self($type->showing($shown), $rows, $known);
    }

    /** For writes, which no profile limits, and for the upkeep. */
    public static function everything(Type $type): self
    {
        return new self($type, null, null);
    }

    public function knows(TypeName $type): bool
    {
        return $this->known === null || $this->known->has($type);
    }
}
