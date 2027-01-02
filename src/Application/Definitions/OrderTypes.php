<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Types\ReferencedTypes;
use App\Application\Types\TypeNames;
use App\Domain\Migrations\Document\MigrationDocuments;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeRepository;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Psr\Clock\ClockInterface;

/** Puts what is done to the types into an order in which each request is accepted. */
final readonly class OrderTypes
{
    public function __construct(
        private TypeRepository $types,
        private PointingFieldReader $pointingFields,
        private FindAffectedProfiles $affectedProfiles,
        private ClockInterface $clock,
    ) {}

    /** @return PlanSteps|DefinitionFindings why there is no order */
    public function __invoke(TypeRoutes $routes): PlanSteps|DefinitionFindings
    {
        $present = new PlannedTypes($this->types, $this->pointingFields);
        $now = new PlannedTypes($this->types, $this->pointingFields);
        $steps = $touched = [];
        /** @var array<string, WantedType> $new */
        $new = [];
        /** @var array<string, non-empty-list<RouteStep>> $ahead */
        $ahead = [];

        foreach ($routes as $one) {
            if ($one->isNew()) {
                $new[$one->name()->value] = $one->wanted;
            } elseif ($one->steps !== []) {
                $ahead[$one->name()->value] = $one->steps;
            }
        }

        while ($new !== [] || $ahead !== []) {
            $waiting = \count($new);

            foreach ($new as $name => $one) {
                if (self::refusalOf($one->definition, $now) === null) {
                    $steps[] = $this->define($one->definition, $now, true);
                    unset($new[$name]);
                }
            }

            if (\count($new) < $waiting) {
                continue;
            }

            $opened = self::next($ahead, $now, false) === null && $new !== [] ? $this->open(array_values($new), $now) : null;

            if ($opened !== null) {
                $steps[] = $opened[0];
                $name = $opened[1]->definition->name->value;
                $ahead[$name] = [$this->rest($opened[1], $now)];
                unset($new[$name]);

                continue;
            }

            // What keeps nobody from writing comes before what does.
            $name = self::next($ahead, $now, false) ?? self::next($ahead, $now, true);

            if ($name === null) {
                return self::refusals(array_values($new), $ahead, $now);
            }

            $one = $ahead[$name][0];
            $step = $one->step;
            $isReady = $step instanceof MigrateTypeStep && !isset($touched[$name]) && self::refusalOf($one->after->definition, $present) === null;
            $steps[] = $isReady ? $step->thatCanBeTried() : $step;
            $now->plan($one->after);
            $touched[$name] = true;

            $ahead[$name] = \array_slice($ahead[$name], 1);
            $ahead = array_filter($ahead, static fn(array $steps): bool => $steps !== []);
        }

        return new PlanSteps(...$steps);
    }

    /**
     * @param array<string, non-empty-list<RouteStep>> $ahead
     *
     * @return string|null the type whose next step is accepted now
     */
    private static function next(array $ahead, PlannedTypes $now, bool $closing): ?string
    {
        return array_find_key($ahead, static fn(array $steps): bool => $steps[0]->closesTheType() === $closing && self::refusalOf($steps[0]->after->definition, $now) === null);
    }

    /**
     * Defines one of a circle without what closes it.
     *
     * @param non-empty-list<WantedType> $new
     *
     * @return array{DefineTypeStep, WantedType}|null
     */
    private function open(array $new, PlannedTypes $now): ?array
    {
        $circle = TypeCircle::among($new);

        foreach ($circle->types as $one) {
            $cut = self::cut($one, $circle);

            if ($cut->definition !== null && self::refusalOf($cut->definition, $now) === null) {
                return [$this->define($cut->definition, $now, false), $one];
            }
        }

        return null;
    }

    private static function cut(WantedType $one, TypeCircle $circle): DefinitionCut
    {
        return new DefinitionCut($one->definition, self::but($circle->names(), $one->definition->name));
    }

    /**
     * @param list<WantedType> $new
     * @param array<string, non-empty-list<RouteStep>> $ahead
     */
    private static function refusals(array $new, array $ahead, PlannedTypes $now): DefinitionFindings
    {
        $findings = new DefinitionFindings();

        if ($new !== []) {
            $circle = TypeCircle::among($new);

            foreach ($circle->types as $one) {
                $needed = self::circleAt($one, self::cut($one, $circle), $circle);
                $findings = $findings->and(\count($needed) > 0 ? $needed : DefinitionFindings::at($one->file, self::refusalOf($one->definition, $now) ?? ErrorReport::none()));
            }
        }

        foreach ($ahead as $steps) {
            $refusal = self::refusalOf($steps[0]->after->definition, $now) ?? ErrorReport::none();
            $step = $steps[0]->step;
            $findings = $findings->and(DefinitionFindings::at($steps[0]->file, $step instanceof MigrateTypeStep && $step->with !== null ? MigrationDocuments::within('definition', $refusal) : $refusal));
        }

        return $findings;
    }

    private function define(TypeDefinition $definition, PlannedTypes $now, bool $isTheFile): DefineTypeStep
    {
        $type = Type::define($this->types->nextId(), $definition, $this->clock->now());
        $type->activate();
        $now->plan($type);

        return new DefineTypeStep($definition, $isTheFile);
    }

    /** What was left out when the type was defined. */
    private function rest(WantedType $one, PlannedTypes $now): RouteStep
    {
        $former = $now->find($one->definition->name) ?? throw new \LogicException('It was defined before.');
        $type = clone $former;
        $type->change($one->definition, $this->clock->now());

        return new RouteStep(new ChangeTypeStep(
            $one->definition,
            $former->version,
            DefinitionComparison::of($former->definition, $one->definition),
            ($this->affectedProfiles)($former->definition, $one->definition, new FieldSuccession(), $former->beginnings, $type->beginnings),
            true,
        ), $type, $one->file);
    }

    private static function refusalOf(TypeDefinition $definition, PlannedTypes $now): ?ErrorReport
    {
        try {
            $references = new ReferencedTypes($now, $now);
            $references->check($definition);
            $references->checkDependents($definition);

            return null;
        } catch (DefinitionNotValid $refusal) {
            return $refusal->findings;
        }
    }

    private static function but(TypeNames $names, TypeName $one): TypeNames
    {
        return new TypeNames(...array_filter(iterator_to_array($names), static fn(TypeName $name): bool => $name->value !== $one->value));
    }

    private static function circleAt(WantedType $one, DefinitionCut $cut, TypeCircle $circle): DefinitionFindings
    {
        $names = implode(', ', array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($circle->names())));

        return new DefinitionFindings(...array_map(
            static fn($at): DefinitionFinding => new DefinitionFinding($one->file, new MappingError($at, 'definition.circle', \sprintf('These types point at each other: %s. One of them has to be defined without the field that closes the circle, and this one cannot be added afterwards. Make one that does not have to be required optional.', $names))),
            $cut->needed,
        ));
    }
}
