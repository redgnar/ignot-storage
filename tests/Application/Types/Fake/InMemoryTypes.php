<?php

declare(strict_types=1);

namespace App\Tests\Application\Types\Fake;

use App\Domain\Objects\Signature;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeHistory;
use App\Domain\Types\TypeId;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;
use App\Domain\Types\VersionBeginning;

final class InMemoryTypes implements TypeRepository
{
    /** @var array<string, Type> */
    private array $types = [];

    /** @var array<string, TypeDefinition> by the name and the version */
    private array $definitions = [];

    /** @var array<string, non-empty-array<string, VersionBeginning>> */
    private array $versions = [];

    public function nextId(): TypeId
    {
        return new TypeId(\sprintf('0195c1a2-7b3e-7f10-9c44-%012d', \count($this->types) + 1));
    }

    public function find(TypeName $name): ?Type
    {
        return isset($this->types[$name->value]) ? clone $this->types[$name->value] : null;
    }

    public function definitionIn(Type $type, TypeVersion $version): TypeDefinition
    {
        return $this->definitions[$type->definition->name->value . ' ' . $version->toString()] ?? throw new \LogicException('There never was such a version.');
    }

    public function history(Type $type): TypeHistory
    {
        return new TypeHistory(...array_values($this->versions[$type->definition->name->value] ?? throw new \LogicException('There is no such type.')));
    }

    public function save(Type $type, ?Signature $signature = null): void
    {
        $this->versions[$type->definition->name->value][$type->version->toString()] = new VersionBeginning($type->version, null, $type->became);
        $this->definitions[$type->definition->name->value . ' ' . $type->version->toString()] = $type->definition;
        $this->types[$type->definition->name->value] = clone $type;
    }
}
