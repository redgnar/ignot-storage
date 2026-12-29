<?php

declare(strict_types=1);

namespace App\Domain\Types;

interface TypeRepository
{
    public function nextId(): string;

    /** In any state. */
    public function find(string $name): ?Type;

    public function save(Type $type): void;
}
