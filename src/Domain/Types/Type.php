<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Field\Fields;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

final class Type
{
    /** @param FieldSuccession $became what a migration has just done with the fields of the version before. Later only the history of the type knows it */
    public function __construct(
        public readonly TypeId $id,
        public private(set) TypeDefinition $definition,
        public private(set) TypeVersion $version,
        public private(set) TypeState $state,
        public readonly \DateTimeImmutable $createdAt,
        public private(set) \DateTimeImmutable $versionCreatedAt,
        public private(set) ?MigrationId $migration = null,
        public private(set) bool $hadFiles = false,
        public private(set) FieldSuccession $became = new FieldSuccession(),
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
     * @throws TypeIsMigrating
     * @throws TypeNeedsMigration when an object that is there would have to be written again, or may not fit any more
     */
    public function change(TypeDefinition $definition, \DateTimeImmutable $now): void
    {
        $this->refuseWhileMigrating();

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
            $this->became = new FieldSuccession();
        }

        $this->definition = $definition;
    }

    /**
     * No object is read or written in another way because of them, so the version stays.
     *
     * @throws TypeIsMigrating
     */
    public function useLookups(Lookups $lookups): void
    {
        $this->refuseWhileMigrating();
        $this->definition = $this->definition->withLookups($lookups);
    }

    /** @throws TypeIsMigrating when there is another one */
    public function beginMigration(MigrationId $migration): void
    {
        $this->refuseWhileMigrating();
        $this->migration = $migration;
    }

    public function abandonMigration(): void
    {
        $this->migration = null;
    }

    public function migrateTo(TypeDefinition $definition, FieldSuccession $became, \DateTimeImmutable $now): void
    {
        $this->hadFiles = $this->keepsFiles();
        $this->became = $became;
        $this->definition = $definition;
        $this->version = $this->version->nextMajor();
        $this->versionCreatedAt = $now;
        $this->migration = null;
    }

    /** @throws TypeIsMigrating */
    public function refuseWhileMigrating(): void
    {
        if ($this->migration !== null) {
            throw TypeIsMigrating::by($this->migration, $this->definition->name);
        }
    }

    /** Also when no field is for files any more: those of a former version are still there. */
    public function keepsFiles(): bool
    {
        return $this->hadFiles || $this->definition->fields->haveFiles();
    }

    /** The same type as somebody sees it. */
    public function showing(Fields $fields): self
    {
        return new self($this->id, $this->definition->showing($fields), $this->version, $this->state, $this->createdAt, $this->versionCreatedAt, $this->migration, $this->keepsFiles());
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
