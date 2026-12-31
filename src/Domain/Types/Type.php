<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeNeedsMigration;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

final class Type
{
    public function __construct(
        public readonly TypeId $id,
        public private(set) TypeDefinition $definition,
        public private(set) TypeVersion $version,
        public private(set) TypeState $state,
        public readonly \DateTimeImmutable $createdAt,
        public private(set) \DateTimeImmutable $versionCreatedAt,
    ) {}

    public static function define(TypeId $id, TypeDefinition $definition, \DateTimeImmutable $now): self
    {
        return new self($id, $definition, TypeVersion::first(), TypeState::Creating, $now, $now);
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

    /**
     * The same definition changes nothing.
     *
     * @throws DefinitionNotValid when it is the definition of another type
     * @throws TypeNeedsMigration when an object that is there would have to be written again, or may not fit any more
     */
    public function change(TypeDefinition $definition, \DateTimeImmutable $now): void
    {
        if ($definition->name->value !== $this->definition->name->value) {
            throw new DefinitionNotValid(ErrorReport::of(new MappingError(JsonPointer::fromString('/name'), 'definition.other_name', \sprintf('It is the definition of "%s". A type keeps its name.', $this->definition->name->value), $definition->name->value)));
        }

        $differences = DefinitionComparison::of($this->definition, $definition);

        if (\count($differences->needingMigration()) > 0) {
            throw TypeNeedsMigration::of($definition->name, $differences);
        }

        if ($differences->makeAVersion()) {
            $this->version = $this->version->nextMinor();
            $this->versionCreatedAt = $now;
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
