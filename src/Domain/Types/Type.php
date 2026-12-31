<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\TypeAlreadyDefined;

final class Type
{
    public function __construct(
        public readonly TypeId $id,
        public private(set) TypeDefinition $definition,
        public readonly TypeVersion $version,
        public private(set) TypeState $state,
        public readonly \DateTimeImmutable $createdAt,
    ) {}

    public static function define(TypeId $id, TypeDefinition $definition, \DateTimeImmutable $now): self
    {
        return new self($id, $definition, TypeVersion::first(), TypeState::Creating, $now);
    }

    /**
     * Until the type is active nobody can have used it, so another definition may take its place.
     *
     * @throws TypeAlreadyDefined
     */
    public function redefine(TypeDefinition $definition): void
    {
        if ($this->isActive() && !$this->definition->equals($definition)) {
            throw TypeAlreadyDefined::named($this->definition->name);
        }

        $this->definition = $definition;
    }

    /** No object is read or written in another way because of them, so the version stays. */
    public function useLookups(Lookups $lookups): void
    {
        $this->definition = $this->definition->withLookups($lookups);
    }

    public function activate(): void
    {
        $this->state = TypeState::Active;
    }

    public function isActive(): bool
    {
        return $this->state === TypeState::Active;
    }
}
