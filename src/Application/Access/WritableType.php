<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\ObjectDocument;
use App\Domain\Access\SentContent;
use App\Domain\Access\TypeRule;
use App\Domain\Access\Visibility;
use App\Domain\Access\WriteAction;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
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
    public function __construct(public VisibleType $visible, private TypeRule $rule, public Type $type, private array $conditions)
    {
        $this->placed = PlacedFields::of($type->definition->fields);
    }

    public function may(WriteAction $action): bool
    {
        return \array_key_exists($action->value, $this->conditions);
    }

    /** With those objects only that it may be done with, before and after it. */
    public function reachedBy(WriteAction $action): VisibleType
    {
        return $this->may($action)
            ? $this->visible->narrowedBy($this->conditions[$action->value])
            : throw new \LogicException('Nobody asks for the condition of what may not be done.');
    }

    /**
     * @param ObjectContent|null $stored null for a new object
     *
     * @throws ObjectNotValid
     */
    public function contentOf(ObjectDocument $sent, ?ObjectContent $stored): ObjectContent
    {
        return SentContent::over($this->rule, $this->type->definition->fields, $stored, $sent->json);
    }

    /** Whether the value of a field can be another one, in a new object or in one that is there. */
    public function isWritable(FieldPath $path): bool
    {
        $placed = $this->placed->at($path);

        return $placed !== null && ($this->may(WriteAction::Create) || $this->may(WriteAction::Change)) && $this->rule->visibilityAt($placed) === Visibility::Write;
    }
}
