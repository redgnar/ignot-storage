<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\FindAffectedProfiles;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\MoveStep;
use App\Domain\Migrations\RenameStep;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\FieldRename;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;

/** Takes a type through one change after the other, and writes down what each of them is. Nothing is saved. */
final class TypeWalk
{
    /** @var list<RouteStep> */
    public private(set) array $steps = [];

    public private(set) bool $losesLookups = false;

    public function __construct(
        public private(set) Type $type,
        private readonly FormulaReader $formulas,
        private readonly FindAffectedProfiles $affectedProfiles,
        private readonly \DateTimeImmutable $now,
    ) {}

    public function isAt(TypeDefinition $definition): bool
    {
        return self::withoutLookups($this->type->definition)->equals(self::withoutLookups($definition));
    }

    public function canChangeTo(TypeDefinition $definition): bool
    {
        return \count(DefinitionComparison::of($this->type->definition, $definition)->needingMigration()) === 0;
    }

    /**
     * Does nothing when the type is that already.
     *
     * @param bool $decidesLookups whether those of the definition are meant, be it none
     * @param DefinitionPath|null $with the file, when it is not that of the type
     */
    public function change(TypeDefinition $sent, bool $decidesLookups, DefinitionPath $file, ?DefinitionPath $with): void
    {
        $definition = $decidesLookups ? $sent : $this->keepingLookups($sent, new FieldSuccession());
        $former = clone $this->type;
        $differences = DefinitionComparison::of($former->definition, $definition);

        if (\count($differences) === 0) {
            return;
        }

        $this->type = clone $former;
        $this->type->change($definition, $this->now);
        $this->steps[] = new RouteStep(new ChangeTypeStep(
            $definition,
            $former->version,
            $differences,
            ($this->affectedProfiles)($former->definition, $definition, new FieldSuccession(), $former->beginnings, $this->type->beginnings),
            $definition->lookups->equals($sent->lookups),
            $with,
        ), $this->type, $file);
    }

    /** @throws MigrationNotValid when the steps are not those from what the type is now */
    public function migrate(MigrationRequest $sent, bool $decidesLookups, DefinitionPath $file, ?DefinitionPath $with): void
    {
        $former = $this->type;
        $became = MigrationPlan::of($former->definition, $sent, $this->formulas)->succession();
        $definition = $decidesLookups ? $sent->definition : $this->keepingLookups($sent->definition, $became);
        $this->type = clone $former;
        $this->type->migrateTo($definition, $became, $this->now);
        $this->steps[] = new RouteStep(new MigrateTypeStep(
            new MigrationRequest($definition, $sent->steps, false),
            $former->version,
            DefinitionComparison::of($former->definition, $definition, ...self::renames($sent)),
            ($this->affectedProfiles)($former->definition, $definition, $became, $former->beginnings, $this->type->beginnings),
            $with,
            $definition->lookups->equals($sent->definition->lookups),
        ), $this->type, $file);
    }

    /** As if the one that runs were over. */
    public function waitFor(Migration $migration, MigrationRequest $request, DefinitionPath $file): void
    {
        $became = MigrationPlan::of($this->type->definition, $request, $this->formulas)->succession();
        $this->type = clone $this->type;
        $this->type->migrateTo($request->definition, $became, $this->now);
        $this->steps[] = new RouteStep(new WaitForMigrationStep($migration), $this->type, $file);
    }

    /** Those of the type, by the new names of their fields. */
    private function keepingLookups(TypeDefinition $sent, FieldSuccession $became): TypeDefinition
    {
        $present = iterator_to_array($this->type->definition->lookups);
        $kept = array_filter(array_map(static fn(Lookup $lookup): ?Lookup => self::following($lookup, $became, $sent->fields), $present));
        $this->losesLookups = $this->losesLookups || \count($kept) < \count($present);

        return $sent->withLookups(new Lookups(...$kept));
    }

    /** @return Lookup|null null when the fields cannot serve it any more */
    private static function following(Lookup $lookup, FieldSuccession $became, Fields $fields): ?Lookup
    {
        try {
            $followed = $lookup->following($became);
            new Lookups(...$followed === null ? [] : [$followed])->checkAgainst($fields);

            return $followed;
        } catch (ValueNotValid) {
            return null;
        }
    }

    /** @return list<FieldRename> */
    private static function renames(MigrationRequest $request): array
    {
        $renames = [];

        foreach ($request->steps as $step) {
            if ($step instanceof RenameStep || $step instanceof MoveStep) {
                $renames[] = new FieldRename($step->from, $step->to);
            }
        }

        return $renames;
    }

    private static function withoutLookups(TypeDefinition $definition): TypeDefinition
    {
        return $definition->withLookups(new Lookups());
    }
}
