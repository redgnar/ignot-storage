<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;

final class InMemoryTypes implements TypeRepository
{
    /** @var array<string, Type> */
    private array $types = [];

    public function nextId(): string
    {
        return \sprintf('id-%d', \count($this->types) + 1);
    }

    public function find(string $name): ?Type
    {
        return isset($this->types[$name]) ? clone $this->types[$name] : null;
    }

    public function save(Type $type): void
    {
        $this->types[$type->definition->name] = clone $type;
    }
}
