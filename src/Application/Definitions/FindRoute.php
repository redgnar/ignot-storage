<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\FindAffectedProfiles;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Migrations\FormulaReader;
use App\Domain\Migrations\MigrationPlan;
use App\Domain\Migrations\MigrationRepository;
use App\Domain\Migrations\MigrationRequest;
use App\Domain\Migrations\MigrationState;
use App\Domain\Migrations\Steps;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Psr\Clock\ClockInterface;

/** Finds the way of a type from what the store has to what the directory says: which files are done, and which come next. */
final readonly class FindRoute
{
    public function __construct(
        private TypeRepository $types,
        private MigrationRepository $migrations,
        private FormulaReader $formulas,
        private FindAffectedProfiles $affectedProfiles,
        private ClockInterface $clock,
    ) {}

    public function __invoke(WantedType $wanted): TypeRoute
    {
        $now = $this->clock->now();

        if ($wanted->current === null) {
            $type = Type::define($this->types->nextId(), $wanted->definition, $now);
            $type->activate();

            return new TypeRoute($wanted, [], $type, false, false, new DefinitionFindings());
        }

        $walk = new TypeWalk(clone $wanted->current, $this->formulas, $this->affectedProfiles, $now);
        $findings = $wanted->migrations === null ? null : $this->walk($walk, $wanted, $wanted->migrations);

        if ($findings === null || \count($findings) > 0) {
            $type = clone $wanted->current;
            $type->migrateTo($wanted->definition, new FieldSuccession(), $now);

            return new TypeRoute($wanted, [], $type, false, false, $findings ?? new DefinitionFindings());
        }

        return new TypeRoute(
            $wanted,
            $walk->steps,
            $walk->type,
            !$wanted->decidesLookups && \count($walk->type->definition->lookups) > 0,
            !$wanted->decidesLookups && $walk->losesLookups,
            new DefinitionFindings(),
        );
    }

    private function walk(TypeWalk $walk, WantedType $wanted, SentMigrations $files): DefinitionFindings
    {
        $running = $walk->type->migration === null ? null : $this->migrations->find($wanted->definition->name, $walk->type->migration);

        if ($running?->state === MigrationState::Blocked) {
            return self::one($wanted->file, 'definition.migration_blocked', \sprintf('The migration %s of the type cannot go on, and has to be abandoned first: %s', $running->id->value, $running->obstacle ?? ''));
        }

        $asked = $running === null ? null : $this->migrations->requestOf($running);

        if ($running !== null) {
            $walk->waitFor($running, $asked, $wanted->file);
        }

        $legs = $this->legs($walk, $wanted, $files, $asked);

        if ($legs instanceof DefinitionFindings) {
            return $legs;
        }

        foreach ($legs as $leg) {
            $findings = self::go($walk, $leg);

            if (\count($findings) > 0) {
                return $findings;
            }
        }

        if ($walk->canChangeTo($wanted->definition)) {
            $walk->change($wanted->definition, $wanted->decidesLookups, $wanted->file, null);

            return new DefinitionFindings();
        }

        try {
            // Such as "audited" switched on, which no step has anything to say about.
            $walk->migrate(new MigrationRequest($wanted->definition, new Steps(), false), $wanted->decidesLookups, $wanted->file, null);

            return new DefinitionFindings();
        } catch (MigrationNotValid) {
            return DefinitionFindings::at($wanted->file, DefinitionComparison::of($walk->type->definition, $wanted->definition)->findings());
        }
    }

    private static function go(TypeWalk $walk, MigrationLeg $leg): DefinitionFindings
    {
        $start = $leg->start;

        if ($start !== null) {
            if (!$walk->canChangeTo($start->definition)) {
                return DefinitionFindings::at($start->path, DefinitionComparison::of($walk->type->definition, $start->definition)->findings());
            }

            $walk->change($start->definition, $start->decidesLookups, $start->path, $start->path);
        }

        try {
            $walk->migrate($leg->request, $leg->migration->decidesLookups, $leg->migration->path, $leg->migration->path);

            return new DefinitionFindings();
        } catch (MigrationNotValid $refusal) {
            return DefinitionFindings::at($leg->migration->path, $refusal->findings);
        }
    }

    /** @return list<MigrationLeg>|DefinitionFindings those that are not done yet, or why nobody can tell */
    private function legs(TypeWalk $walk, WantedType $wanted, SentMigrations $files, ?MigrationRequest $running): array|DefinitionFindings
    {
        if (\count($files) === 0) {
            return [];
        }

        $done = $this->done($wanted->current ?? $walk->type, $running, $files);
        $skipped = array_filter(iterator_to_array($files), static fn(SentMigration $file): bool => \in_array($file->number, $done->skipped, true));

        if ($skipped !== []) {
            return self::each($skipped, 'definition.migration_skipped', 'The type is past this file, and never did it. Give it a number after the last one.');
        }

        if ($done->last !== null) {
            return self::notDoneOtherwise(MigrationLeg::after($files, $done->last), $done);
        }

        // Somebody defined it as a whole, and its objects never were anything else.
        if ($walk->isAt($wanted->definition)) {
            return [];
        }

        $legs = MigrationLeg::after($files, null);
        $fitting = array_filter($legs, fn(MigrationLeg $leg): bool => $this->fits($walk, $leg));

        if (\count($fitting) > 1) {
            $paths = implode(', ', array_map(static fn(MigrationLeg $leg): string => $leg->migration->path->value, $fitting));

            return self::each(array_column($fitting, 'migration'), 'definition.several_fit', \sprintf('The type never was what one of its files leads to, and more than one could come next: %s. Bring the type to what one of the files says first.', $paths));
        }

        return $fitting === [] ? [] : self::notDoneOtherwise(\array_slice($legs, array_key_first($fitting)), $done);
    }

    /**
     * @param list<MigrationLeg> $legs
     *
     * @return list<MigrationLeg>|DefinitionFindings
     */
    private static function notDoneOtherwise(array $legs, DoneFiles $done): array|DefinitionFindings
    {
        $again = array_filter(array_column($legs, 'migration'), static fn(SentMigration $file): bool => \count($file->request->steps ?? []) > 0 && $done->hasOtherwise(MigrationElement::ofFile($file)));

        return $again === [] ? $legs : self::each($again, 'definition.migration_changed', 'Its steps are done already, and led to another definition than the file says now. Put back what the file said, and write a new one for what is different. When the steps are meant a second time, the file of the first time has to be there.');
    }

    private function done(Type $type, ?MigrationRequest $running, SentMigrations $files): DoneFiles
    {
        $requests = $passed = [];

        foreach ($this->migrations->ofType($type) as $migration) {
            if ($migration->state === MigrationState::Switched) {
                $requests[$migration->to()->value] = $migration;
            }
        }

        foreach ($this->types->history($type) as $one) {
            $migration = $one->version->minor->value === 0 ? $requests[$one->version->major->value] ?? null : null;
            $passed[] = new MigrationElement($this->types->definitionIn($type, $one->version), $migration === null ? null : $this->migrations->requestOf($migration)->steps);
        }

        if ($running !== null) {
            $passed[] = new MigrationElement($running->definition, $running->steps);
        }

        $elements = [];

        foreach ($files as $file) {
            $elements[$file->number] = MigrationElement::ofFile($file);
        }

        return DoneFiles::of($passed, $elements);
    }

    private function fits(TypeWalk $walk, MigrationLeg $leg): bool
    {
        if ($leg->start !== null && !$walk->canChangeTo($leg->start->definition)) {
            return false;
        }

        try {
            MigrationPlan::of($leg->start->definition ?? $walk->type->definition, $leg->request, $this->formulas);

            return true;
        } catch (MigrationNotValid) {
            return false;
        }
    }

    /** @param array<SentMigration> $files */
    private static function each(array $files, string $code, string $message): DefinitionFindings
    {
        return new DefinitionFindings()->and(...array_map(static fn(SentMigration $file): DefinitionFindings => self::one($file->path, $code, $message), array_values($files)));
    }

    private static function one(DefinitionPath $file, string $code, string $message): DefinitionFindings
    {
        return DefinitionFindings::at($file, ErrorReport::of(new MappingError(JsonPointer::root(), $code, $message)));
    }
}
