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
use App\Domain\Types\Lookups;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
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

        if ($running !== null) {
            $walk->waitFor($running, $this->migrations->requestOf($running), $wanted->file);
        }

        $legs = $this->legs($walk, $wanted, $files);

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
    private function legs(TypeWalk $walk, WantedType $wanted, SentMigrations $files): array|DefinitionFindings
    {
        if (\count($files) === 0) {
            return [];
        }

        $done = $this->lastDone($walk->type, $files);

        if ($done !== null) {
            return MigrationLeg::after($files, $done);
        }

        // Somebody defined it as a whole, and its objects never were anything else.
        if ($walk->isAt($wanted->definition)) {
            return [];
        }

        $legs = MigrationLeg::after($files, null);
        $fitting = array_filter($legs, fn(MigrationLeg $leg): bool => $this->fits($walk, $leg));

        if (\count($fitting) > 1) {
            $paths = implode(', ', array_map(static fn(MigrationLeg $leg): string => $leg->migration->path->value, $fitting));

            return new DefinitionFindings()->and(...array_map(
                static fn(MigrationLeg $leg): DefinitionFindings => self::one($leg->migration->path, 'definition.several_fit', \sprintf('The type never was what one of its files leads to, and more than one could come next: %s. Bring the type to what one of the files says first.', $paths)),
                array_values($fitting),
            ));
        }

        return $fitting === [] ? [] : \array_slice($legs, array_key_first($fitting));
    }

    /** @return int|null the number of the file that says what the type was last, whatever its lookups were */
    private function lastDone(Type $type, SentMigrations $files): ?int
    {
        $numbers = [];

        // Two can lead to the same, such as one that takes the other back.
        foreach ($files as $file) {
            $numbers[self::key($file->definition)] = $file->number;
        }

        // The store knows nothing of a version that is still to come.
        $number = $numbers[self::key($type->definition)] ?? null;

        foreach (array_reverse(iterator_to_array($this->types->history($type), false)) as $one) {
            $number ??= $numbers[self::key($this->types->definitionIn($type, $one->version))] ?? null;
        }

        return $number;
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

    private static function key(TypeDefinition $definition): string
    {
        return hash('xxh128', var_export($definition->withLookups(new Lookups()), true));
    }

    private static function one(DefinitionPath $file, string $code, string $message): DefinitionFindings
    {
        return DefinitionFindings::at($file, ErrorReport::of(new MappingError(JsonPointer::root(), $code, $message)));
    }
}
