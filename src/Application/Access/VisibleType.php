<?php

declare(strict_types=1);

namespace App\Application\Access;

use App\Application\Objects\Filter\ObjectFilter;
use App\Application\Objects\LocatedField;
use App\Application\Types\TypeNames;
use App\Domain\Access\FieldRule;
use App\Domain\Access\PastRule;
use App\Domain\Access\TypeRule;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Type;
use App\Domain\Types\TypeName;

/** What somebody sees of a type. Nothing that is given one can get at the whole type, and show more by mistake. */
final readonly class VisibleType
{
    /**
     * @param Type $type with the fields they see only: a hidden one is not there, and a MaskedField stands for a masked one
     * @param ObjectFilter|null $rows the condition every visible object meets, null when all of them are
     * @param TypeNames|null $known the types that exist for who reads, null when all of them do
     * @param bool $isWhole whether nothing of the type is kept back, no object and no field
     * @param PastRule|null $past null when nothing of a former version is kept back either
     */
    private function __construct(public Type $type, public ?ObjectFilter $rows, public ?TypeNames $known, public bool $isWhole, private ?PastRule $past) {}

    /**
     * @param Type $type the whole one
     *
     * @return self|null null when nothing of it is shown, or the rule does not fit it
     */
    public static function by(TypeRule $rule, Type $type, ?ObjectFilter $rows, TypeNames $known): ?self
    {
        $shown = self::fits($rule, $type->definition->fields) ? $rule->shown($type->definition->fields) : null;

        return $shown === null ? null : new self($type->showing($shown), $rows, $known, $rows === null && $rule->showsAllOf($type->definition->fields), new PastRule($rule, $type->definition->fields));
    }

    /** Whether every field the rule names is there. One that is gone may have another name now, under which nothing hides it. */
    public static function fits(TypeRule $rule, Fields $fields): bool
    {
        return array_all(iterator_to_array($rule->fields), static fn(FieldRule $field): bool => LocatedField::find($fields, $field->field->value) !== null);
    }

    /** For writes, which no profile limits, and for the upkeep. */
    public static function everything(Type $type): self
    {
        return new self($type, null, null, true, null);
    }

    /**
     * What they see of what a former version with the same major number wrote.
     *
     * @param Fields $then every field of that version
     *
     * @return Fields|null null when nothing is seen
     */
    public function since(Fields $then): ?Fields
    {
        return $this->past === null ? $this->type->definition->fields : $this->past->since($then);
    }

    /**
     * What they see of what a version before a migration wrote.
     *
     * @param Fields $then every field of that version
     * @param FieldSuccession $became what those have become until now
     *
     * @return Fields|null null when nothing is seen
     */
    public function before(Fields $then, FieldSuccession $became): ?Fields
    {
        return $this->past === null ? $then : $this->past->before($then, $became);
    }

    /** @param Fields $seen of a former version */
    public function withFieldsOf(Fields $seen): self
    {
        return clone($this, ['type' => $this->type->showing($seen)]);
    }

    public function knows(TypeName $type): bool
    {
        return $this->known === null || $this->known->has($type);
    }
}
