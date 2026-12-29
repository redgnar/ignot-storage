<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Domain\Types\Type;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;

final class InMemoryTypes implements TypeRepository
{
    /** @var array<string, Type> */
    private array $types = [];

    public function nextId(): TypeId
    {
        return new TypeId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', \count($this->types) + 1));
    }

    public function find(TypeName $name): ?Type
    {
        return isset($this->types[$name->value]) ? clone $this->types[$name->value] : null;
    }

    public function save(Type $type): void
    {
        $this->types[$type->definition->name->value] = clone $type;
    }
}
