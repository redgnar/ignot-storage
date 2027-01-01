<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Files\FieldMoves;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Types\Change\FieldOrigins;
use App\Domain\Types\Change\FieldSuccession;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\ListField;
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

    public function computes(FieldPath $field): bool
    {
        return isset($this->formulas[$field->value]);
    }

    /** What the fields of the former definition become. */
    public function succession(): FieldSuccession
    {
        $places = $others = [];

        foreach (PlacedFields::of($this->new->fields) as $placed) {
            $places[$this->origins->of($placed->path)->path->value ?? ''] = $placed->path;
        }

        foreach (PlacedFields::of($this->former->fields) as $path => $placed) {
            if (($places[$path]->value ?? null) !== $path) {
                $others[$path] = $places[$path] ?? null;
            }
        }

        return new FieldSuccession($others);
    }

    /** Of the fields for files that do not stay where they are. */
    public function fileMoves(): FieldMoves
    {
        $places = $moves = [];

        foreach (self::filePaths($this->new) as $path) {
            $places[$this->origins->of($path)->path->value ?? ''] = $path;
        }

        foreach (self::filePaths($this->former) as $path) {
            $place = $places[$path->value] ?? null;

            if ($place?->value !== $path->value) {
                $moves[$path->value] = $place;
            }
        }

        return new FieldMoves($moves);
    }

    /** The same object always gives the same answer. */
    public function apply(ObjectContent $former): MigratedObject
    {
        return Transformation::of($former, $this->new->fields, $this->origins, $this->casts, $this->formulas);
    }

    /** @return list<FieldPath> */
    private static function filePaths(TypeDefinition $definition): array
    {
        $paths = [];

        foreach (PlacedFields::of($definition->fields) as $placed) {
            if (($placed->field instanceof ListField ? $placed->field->of : $placed->field) instanceof FileField) {
                $paths[] = $placed->path;
            }
        }

        return $paths;
    }
}
