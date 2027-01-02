<?php

declare(strict_types=1);

namespace App\Application\Definitions;

use App\Application\Access\FindAffectedProfiles;
use App\Application\Objects\Port\PointingFieldReader;
use App\Application\Types\ReferencedTypes;
use App\Application\Types\TypeNames;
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
    public function __invoke(WantedTypes $wanted): PlanSteps|DefinitionFindings
    {
        $now = new PlannedTypes($this->types, $this->pointingFields);
        $steps = [];
        $new = $changed = [];

        foreach ($wanted as $one) {
            if ($one->current === null) {
                $new[] = $one;
            } elseif (\count($one->differences()) > 0) {
                $changed[] = $one;
            }
        }

        while ($new !== []) {
            $next = array_find_key($new, static fn(WantedType $one): bool => self::refusalOf($one->definition, $now) === null);

            if ($next !== null) {
                $steps[] = $this->define($new[$next]->definition, $now, true);
                unset($new[$next]);

                continue;
            }

            $circle = TypeCircle::among(array_values($new));
            $needed = new DefinitionFindings();

            foreach ($circle->types as $one) {
                $cut = new DefinitionCut($one->definition, self::but($circle->names(), $one->definition->name));

                if ($cut->definition !== null) {
                    $steps[] = $this->define($cut->definition, $now, false);
                    $changed[] = $one;
                    $new = array_filter($new, static fn(WantedType $other): bool => $other !== $one);

                    continue 2;
                }

                $needed = $needed->and(self::circleAt($one, $cut, $circle));
            }

            return $needed;
        }

        foreach ($changed as $one) {
            $refusal = self::refusalOf($one->definition, $now);

            if ($refusal !== null) {
                return DefinitionFindings::at($one->file, $refusal);
            }

            $steps[] = $this->change($one, $now);
        }

        return new PlanSteps(...$steps);
    }

    private function define(TypeDefinition $definition, PlannedTypes $now, bool $isTheFile): DefineTypeStep
    {
        $type = Type::define($this->types->nextId(), $definition, $this->clock->now());
        $type->activate();
        $now->plan($type);

        return new DefineTypeStep($definition, $isTheFile);
    }

    private function change(WantedType $one, PlannedTypes $now): ChangeTypeStep
    {
        $former = $now->find($one->definition->name) ?? throw new \LogicException('It was defined before.');
        $type = clone $former;
        $type->change($one->definition, $this->clock->now());
        $now->plan($type);

        return new ChangeTypeStep(
            $one->definition,
            $former->version,
            DefinitionComparison::of($former->definition, $one->definition),
            ($this->affectedProfiles)($former->definition, $one->definition, new FieldSuccession(), $type->beginnings),
            $one->isTheFile,
        );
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
