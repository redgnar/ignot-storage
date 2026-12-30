<?php

declare(strict_types=1);

namespace App\Application\Objects\Selection;

use App\Application\Objects\Port\ReferrerReader;
use App\Application\Types\Exception\TypeNotFound;
use App\Application\Types\GetType;
use App\Domain\Types\Field\OnDelete;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** The types of one selection, each of them read once. */
final class SelectedTypes
{
    /** @var array<string, Type> */
    private array $types = [];

    /** @var array<string, array<string, Type>> */
    private array $dependents = [];

    public function __construct(private readonly GetType $getType, private readonly ReferrerReader $referrers) {}

    /** @throws TypeNotFound */
    public function named(TypeName $name): Type
    {
        return $this->types[$name->value] ??= ($this->getType)($name);
    }

    /** The type of this name whose objects depend on those of another. */
    public function dependent(string $name, TypeName $on): ?Type
    {
        if (!isset($this->dependents[$on->value])) {
            $this->dependents[$on->value] = [];

            foreach ($this->referrers->fields($on) as $pointing) {
                if ($pointing->onDelete === OnDelete::Cascade) {
                    $this->dependents[$on->value][$pointing->type->definition->name->value] = $pointing->type;
                }
            }
        }

        return $this->dependents[$on->value][$name] ?? null;
    }
}
