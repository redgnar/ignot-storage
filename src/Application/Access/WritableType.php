<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\EveryFilter;
use App\Application\Objects\Filter\ObjectFilter;
use App\Domain\Access\TypeRule;
use App\Domain\Access\Visibility;
use App\Domain\Access\WriteAction;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Type;

/** What somebody may do with a type. What is not here, they may not. */
final readonly class WritableType
{
    private PlacedFields $placed;

    /**
     * @param VisibleType $visible what they see of it
     * @param Type $type the whole one
     * @param array<string, ObjectFilter|null> $conditions of every action they may do, by its name: what an object has to meet, null when it can be any one they see
     */
    public function __construct(public VisibleType $visible, private TypeRule $rule, Type $type, private array $conditions)
    {
        $this->placed = PlacedFields::of($type->definition->fields);
    }

    public function may(WriteAction $action): bool
    {
        return \array_key_exists($action->value, $this->conditions);
    }

    /** @return ObjectFilter|null what the object has to meet, and that it is seen is a part of it */
    public function condition(WriteAction $action): ?ObjectFilter
    {
        if (!$this->may($action)) {
            throw new \LogicException('Nobody asks for the condition of what may not be done.');
        }

        $filters = array_values(array_filter([$this->visible->rows, $this->conditions[$action->value]], static fn(?ObjectFilter $filter): bool => $filter !== null));

        return isset($filters[1]) ? new EveryFilter(...$filters) : $filters[0] ?? null;
    }

    /** Whether the value of a field can be another one, in a new object or in one that is there. */
    public function isWritable(FieldPath $path): bool
    {
        $placed = $this->placed->at($path);

        return $placed !== null && ($this->may(WriteAction::Create) || $this->may(WriteAction::Change)) && $this->rule->visibilityAt($placed) === Visibility::Write;
    }
}
