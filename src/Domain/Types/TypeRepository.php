<?php

declare(strict_types=1);

namespace App\Domain\Types;

interface TypeRepository
{
    public function nextId(): TypeId;

    /** In any state. */
    public function find(TypeName $name): ?Type;

    public function save(Type $type): void;

    /** Every version a type ever had keeps its definition. */
    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition;

    public function history(Type $type): TypeHistory;
}
