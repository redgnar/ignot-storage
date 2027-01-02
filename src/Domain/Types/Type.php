<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Migrations\MigrationId;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\FieldBeginnings;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\TypeAlreadyDefined;
use App\Domain\Types\Exception\TypeIsMigrating;
use App\Domain\Types\Exception\TypeNeedsMigration;
use App\Domain\Types\Exception\UnexpectedVersion;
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
        public private(set) FieldBeginnings $beginnings = new FieldBeginnings(),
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
     * The same definition changes nothing, whatever version was expected: a change may be sent again.
     *
     * @throws DefinitionNotValid when it is the definition of another type
     * @throws TypeIsMigrating
     * @throws UnexpectedVersion
     * @throws TypeNeedsMigration when an object that is there would have to be written again, or may not fit any more
     */
    public function change(TypeDefinition $definition, \DateTimeImmutable $now, ?ExpectedVersion $expected = null): void
    {
        $this->refuseWhileMigrating();

        if ($definition->name->value !== $this->definition->name->value) {
            throw new DefinitionNotValid(ErrorReport::of(new MappingError(JsonPointer::fromString('/name'), 'definition.other_name', \sprintf('It is the definition of "%s". A type keeps its name.', $this->definition->name->value), $definition->name->value)));
        }

        if (!$this->definition->equals($definition)) {
            $expected?->check($this->version);
        }

        $differences = DefinitionComparison::of($this->definition, $definition);

        if (\count($differences->needingMigration()) > 0) {
            throw TypeNeedsMigration::of($definition->name, $differences);
        }

        if (\count($differences) === 0 && !$this->definition->equals($definition)) {
            throw new \LogicException(\sprintf('The comparison of two definitions of "%s" says nothing of their difference.', $definition->name->value));
        }

        if ($differences->makeAVersion()) {
            $this->version = $this->version->nextMinor();
            $this->versionCreatedAt = $now;
            $this->became = new FieldSuccession();
            $this->beginnings = $this->beginnings->following($this->definition->fields, $this->became, $definition->fields, $this->version->major);
        }

        $this->definition = $definition;
    }

    /**
     * No object is read or written in another way because of them, so the version stays.
     *
     * @throws TypeIsMigrating
     * @throws UnexpectedVersion when they are others
     */
    public function useLookups(Lookups $lookups, ?ExpectedVersion $expected = null): void
    {
        $this->refuseWhileMigrating();

        if (!$this->definition->lookups->equals($lookups)) {
            $expected?->check($this->version);
        }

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
        $this->beginnings = $this->beginningsAfter($definition, $became);
        $this->definition = $definition;
        $this->version = $this->version->nextMajor();
        $this->versionCreatedAt = $now;
        $this->migration = null;
    }

    /**
     * When a migration has given it another definition.
     *
     * @param FieldSuccession $became what the migration does with the fields
     */
    public function beginningsAfter(TypeDefinition $definition, FieldSuccession $became): FieldBeginnings
    {
        return $this->beginnings->following($this->definition->fields, $became, $definition->fields, $this->version->nextMajor()->major);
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
