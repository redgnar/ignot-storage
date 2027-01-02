<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Objects\Signature;

interface TypeRepository
{
    public function nextId(): TypeId;

    /** In any state. */
    public function find(TypeName $name): ?Type;

    /** @param Signature|null $signature null when nobody changed its definition */
    public function save(Type $type, ?Signature $signature = null): void;

    /** Every version a type ever had keeps its definition. */
    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition;

    public function history(Type $type): TypeHistory;
}
