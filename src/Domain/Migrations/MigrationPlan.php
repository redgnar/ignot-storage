<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Change\FieldOrigins;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\TypeDefinition;

/** Steps that were checked against both definitions, and can be made with every object. */
final readonly class MigrationPlan
{
    /**
     * @param array<string, OnError> $casts by the new paths of the fields
     * @param array<string, Formula> $formulas by the new paths of the fields
     */
    public function __construct(
        public TypeDefinition $former,
        public TypeDefinition $new,
        private FieldOrigins $origins,
        private array $casts,
        private array $formulas,
    ) {}

    /** @throws MigrationNotValid with everything that is wrong */
    public static function of(TypeDefinition $former, MigrationRequest $request, FormulaReader $formulas): self
    {
        return StepRules::plan($former, $request, $formulas);
    }

    /** Whether the field keeps values that may not fit any more. */
    public function casts(FieldPath $field): bool
    {
        return isset($this->casts[$field->value]);
    }

    /** The same object always gives the same answer. */
    public function apply(ObjectContent $former): MigratedObject
    {
        return Transformation::of($former, $this->new->fields, $this->origins, $this->casts, $this->formulas);
    }
}
