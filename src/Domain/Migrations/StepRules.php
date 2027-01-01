<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Migrations\Exception\FormulaNotValid;
use App\Domain\Migrations\Exception\MigrationNotValid;
use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\Difference;
use App\Domain\Types\Change\DifferenceKind;
use App\Domain\Types\Change\FieldOrigins;
use App\Domain\Types\Change\FieldRename;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Change\PlacedFields;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinition;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/**
 * Holds the steps of a migration to the differences between the two definitions, so that no value is lost through a
 * forgotten line. First each step alone, and what they say together only when those are right.
 */
final class StepRules
{
    /** @var list<MappingError> */
    private array $findings = [];

    /** @var array<string, JsonPointer> each cast by the new path of its field */
    private array $casts = [];

    /** @var array<string, JsonPointer> each computed value by the new path of its field */
    private array $sets = [];

    /** @var array<string, JsonPointer> each field that goes, by its former path */
    private array $removals = [];

    /** @var array<string, Formula> */
    private array $formulas = [];

    private readonly PlacedFields $formerFields;

    private readonly PlacedFields $newFields;

    private readonly FieldOrigins $origins;

    /** @var list<FieldRename> */
    private readonly array $renames;

    private function __construct(private readonly TypeDefinition $former, private readonly TypeDefinition $new, private readonly Steps $steps, private readonly FormulaReader $reader)
    {
        $this->formerFields = PlacedFields::of($former->fields);
        $this->newFields = PlacedFields::of($new->fields);
        $renames = [];

        foreach ($steps as $step) {
            if ($step instanceof RenameStep || $step instanceof MoveStep) {
                $renames[] = new FieldRename($step->from, $step->to);
            }
        }

        $this->renames = $renames;
        $this->origins = new FieldOrigins($this->formerFields, $this->newFields, ...$renames);
    }

    /** @throws MigrationNotValid */
    public static function plan(TypeDefinition $former, MigrationRequest $request, FormulaReader $reader): MigrationPlan
    {
        $rules = new self($former, $request->definition, $request->steps, $reader);

        if ($former->name->value !== $request->definition->name->value) {
            $rules->refuse(self::inDefinition(JsonPointer::fromString('/name')), 'definition.other_name', \sprintf('It is the definition of "%s". A type keeps its name.', $former->name->value));
        } else {
            $rules->steps();
        }

        $rules->refuseIfWrong();
        $rules->differences();
        $rules->refuseIfWrong();

        $casts = [];

        foreach ($request->steps as $step) {
            if ($step instanceof CastStep) {
                $casts[$step->field->value] = $step->onError;
            }
        }

        return new MigrationPlan($former, $request->definition, $rules->origins, $casts, $rules->formulas);
    }

    /** @throws MigrationNotValid */
    private function refuseIfWrong(): void
    {
        if ($this->findings !== []) {
            throw new MigrationNotValid(ErrorReport::of(...$this->findings));
        }
    }

    private function steps(): void
    {
        // The fields that get their values by a step, by their new paths.
        $given = [];

        foreach ($this->steps as $index => $step) {
            $at = JsonPointer::fromSegments(['steps', $index]);

            if ($step instanceof RenameStep || $step instanceof MoveStep) {
                $at = $at->append($step instanceof RenameStep ? 'rename' : 'move');
                $from = $this->known($this->formerFields, $step->from, $at->append('from'), 'former');
                $to = $this->known($this->newFields, $step->to, $at->append('to'), 'new');
                $this->once($this->removals, $step->from, $at->append('from'), 'Another step takes the values of "%s" already.');
                $this->once($given, $step->to, $at->append('to'), 'Another step gives "%s" its values already.');

                if ($from !== null && $to !== null) {
                    $this->place($step, $from, $to, $at);
                }
            } elseif ($step instanceof RemoveStep) {
                $at = $at->append('remove')->append('field');
                $this->known($this->formerFields, $step->field, $at, 'former');
                $this->once($this->removals, $step->field, $at, 'Another step takes the values of "%s" already.');
            } elseif ($step instanceof SetStep) {
                $at = $at->append('set');
                $this->once($given, $step->field, $at->append('field'), 'Another step gives "%s" its values already.');
                $this->once($this->sets, $step->field, $at->append('field'), null);
                $this->formula($step, $at);
            } elseif ($step instanceof CastStep) {
                $at = $at->append('cast');
                $this->known($this->newFields, $step->field, $at->append('field'), 'new');
                $this->once($this->casts, $step->field, $at->append('field'), 'Another step casts "%s" already.');
            }
        }

        foreach (array_intersect_key($this->casts, $this->sets) as $path => $at) {
            $this->refuse($at, 'migration.contradiction', \sprintf('Another step computes "%s", so there is nothing to cast.', $path));
        }

        // A field that takes the values of another one is not a removed one.
        foreach ($this->renames as $rename) {
            unset($this->removals[$rename->from->value]);
        }
    }

    /** @param string $path one that is there, because the steps were checked first and a difference is about a field */
    private function inNew(string $path): PlacedField
    {
        $field = $this->newFields->at(new FieldPath($path));

        if ($field === null) {
            throw new \LogicException(\sprintf('The new definition has no field "%s".', $path));
        }

        return $field;
    }

    private function known(PlacedFields $fields, FieldPath $path, JsonPointer $at, string $which): ?PlacedField
    {
        $field = $fields->at($path);

        if ($field === null) {
            $this->refuse($at, 'migration.unknown_field', \sprintf('The %s definition has no field "%s".', $which, $path->value));
        }

        return $field;
    }

    /**
     * @param array<string, JsonPointer> $seen
     * @param string|null $complaint null when somebody else complains
     */
    private function once(array &$seen, FieldPath $path, JsonPointer $at, ?string $complaint): void
    {
        if (isset($seen[$path->value]) && $complaint !== null) {
            $this->refuse($at, 'migration.contradiction', \sprintf($complaint, $path->value));
        }

        $seen[$path->value] ??= $at;
    }

    private function place(RenameStep|MoveStep $step, PlacedField $from, PlacedField $to, JsonPointer $at): void
    {
        $isSamePlace = ($to->part === null ? null : $this->origins->of($to->part->path)?->path->value) === $from->part?->path->value
            && ($to->part === null) === ($from->part === null);

        if (!$isSamePlace && ($from->isInList() || $to->isInList())) {
            $this->refuse($at, 'migration.not_possible', 'Every entry of a list has its own values, so a field cannot come into a list or leave it.');
        } elseif ($isSamePlace !== $step instanceof RenameStep) {
            $this->refuse($at, 'migration.other_place', $isSamePlace ? 'The field stays in its place. Use "rename".' : 'The field gets another place. Use "move".');
        } elseif ($isSamePlace && $from->field->name->value === $to->field->name->value) {
            $this->refuse($at, 'migration.no_difference', 'The field keeps its name.');
        }
    }

    private function formula(SetStep $step, JsonPointer $at): void
    {
        $field = $this->known($this->newFields, $step->field, $at->append('field'), 'new');

        if ($field === null) {
            return;
        }

        $list = $field->list();
        $list = $list === null ? null : $this->origins->of($list->path);

        if (!$field->field instanceof SimpleField || $field->field instanceof FileField) {
            $this->refuse($at->append('field'), 'migration.not_possible', $field->field instanceof FileField ? 'A file cannot be computed.' : 'Only a field with one value can be computed. Name a field of the structure.');
        } elseif ($field->isInList() && $list === null) {
            $this->refuse($at->append('field'), 'migration.not_possible', 'The list is new, so there are no entries to compute it for.');
        } else {
            try {
                $this->formulas[$step->field->value] = $this->reader->read($step->value, $field->field, $this->formerFields, $list);
            } catch (FormulaNotValid $refusal) {
                foreach ($refusal->findings as $finding) {
                    $this->refuse($at->append('value'), $finding->code, $finding->message);
                }
            }
        }
    }

    private function differences(): void
    {
        $differences = DefinitionComparison::of($this->former, $this->new, ...$this->renames);
        $needing = $differences->needingMigration();

        if (\count($needing) === 0 && \count($this->steps) === 0) {
            $this->refuse(self::inDefinition(JsonPointer::root()), 'migration.not_needed', 'Nothing here needs a migration. The definition of the type can be changed in place.');
        }

        $changed = $kinds = $removed = [];

        foreach ($differences as $difference) {
            $path = $difference->field->value ?? '';

            match ($difference->kind) {
                DifferenceKind::Removal => $this->removal($difference, $path),
                DifferenceKind::RequiredField, DifferenceKind::Field => $this->newField($difference, $path),
                DifferenceKind::Kind => $this->kind($difference, $path),
                DifferenceKind::Required, DifferenceKind::NarrowerLimit, DifferenceKind::Digits, DifferenceKind::OnDelete => $this->values($difference, $path),
                DifferenceKind::Target => $this->impossible($difference, 'A field points at objects of one type for good. Add a field for the other type.'),
                DifferenceKind::Option => $this->option($difference),
                default => null,
            };

            if ($difference->kind === DifferenceKind::Removal) {
                $removed[$path] = $difference;
            } elseif ($difference->kind === DifferenceKind::Field || $difference->kind->needsMigration()) {
                $changed[$path] = $difference;
            }

            if ($difference->kind === DifferenceKind::Kind) {
                $kinds[$path] = $difference;
            }
        }

        $this->needless($changed, $kinds, $removed);
    }

    private function removal(Difference $difference, string $path): void
    {
        if (!isset($this->removals[$path])) {
            $this->missing($difference, \sprintf('The field "%s" is not there any more. Say with "remove" that its values go, or where they go with "rename" or "move".', $path));
        }
    }

    private function newField(Difference $difference, string $path): void
    {
        $new = $this->inNew($path);
        $inside = [];

        foreach ($this->newFields as $inner) {
            if ($inner->part === $new) {
                $inside[] = $inner;
            }
        }

        $given = array_any($inside, fn(PlacedField $inner): bool => $this->isGiven($inner->path));

        foreach ($given ? $inside : [] as $inner) {
            if ($inner->field->required && !$this->isGiven($inner->path)) {
                $this->refuse(self::inDefinition($inner->at->append('required')), 'migration.step_missing', \sprintf('The field "%s" always has a value, and no step gives it one.', $inner->path->value));
            }
        }

        if ($difference->kind === DifferenceKind::RequiredField && !$given && !isset($this->sets[$path])) {
            $new->field instanceof ListField || $new->field instanceof FileField
                ? $this->impossible($difference, \sprintf('No step gives a value to the new field "%s". Make it one that is not required.', $path))
                : $this->missing($difference, \sprintf('The field "%s" is new and always has a value. Say with "set" which.', $path));
        }
    }

    private function isGiven(FieldPath $path): bool
    {
        return isset($this->sets[$path->value]) || $this->origins->of($path) !== null;
    }

    private function kind(Difference $difference, string $path): void
    {
        $former = $this->origins->of(new FieldPath($path));

        if ($former === null || !KindCast::isPossible($former->field, $this->inNew($path)->field)) {
            $this->impossible($difference, \sprintf('Values of "%s" cannot become ones of this kind. Give the field another name, compute it with "set", and remove the former one.', $path));
        } elseif (!isset($this->casts[$path])) {
            $this->missing($difference, \sprintf('The values of "%s" become ones of another kind. Say with "cast" what happens to those that cannot.', $path));
        }
    }

    private function values(Difference $difference, string $path): void
    {
        if (!isset($this->casts[$path]) && !isset($this->sets[$path]) && !$this->isComputedInside($path)) {
            $this->missing($difference, \sprintf('What is there in "%s" may not fit any more. Say with "cast" what happens then, or compute it with "set".', $path));
        }
    }

    /** An object without the structure gets one with the computed values. */
    private function isComputedInside(string $path): bool
    {
        return $this->inNew($path)->field instanceof StructureField
            && array_any(array_keys($this->sets), fn(string $set): bool => $this->inNew($set)->part?->path->value === $path);
    }

    private function option(Difference $difference): void
    {
        $lost = match (true) {
            $this->former->versioned && $difference->at->toString() === '/versioned' => 'the revisions of its objects',
            $this->former->audited && $difference->at->toString() === '/audited' => 'who changed its objects',
            default => null,
        };

        if ($lost !== null) {
            $this->impossible($difference, \sprintf('It cannot be switched off, because %s would be lost.', $lost));
        }
    }

    /**
     * @param array<string, Difference> $changed what touches values, by the new paths
     * @param array<string, Difference> $kinds those of them that make another kind
     * @param array<string, Difference> $removed by the former paths
     */
    private function needless(array $changed, array $kinds, array $removed): void
    {
        foreach (array_diff_key($this->removals, $removed) as $path => $at) {
            $part = $this->formerFields->at(new FieldPath($path))?->part?->path->value;
            $this->refuse($at, 'migration.no_difference', $part !== null && isset($removed[$part])
                ? \sprintf('The field "%s" goes with "%s".', $path, $part)
                : \sprintf('The new definition has the field "%s" too.', $path));
        }

        foreach ($this->casts as $path => $at) {
            if (!isset($changed[$path]) || $this->origins->of(new FieldPath($path)) === null) {
                $this->refuse($at, 'migration.no_difference', \sprintf('The values of "%s" fit as they are, or there are none.', $path));
            }
        }

        foreach ($this->sets as $path => $at) {
            $part = $this->inNew($path)->part;
            $isInNew = $part !== null && $this->origins->of($part->path) === null;
            $isInRequired = $part !== null && $part->field instanceof StructureField && isset($changed[$part->path->value]);

            if (!$isInNew && !$isInRequired && !isset($changed[$path])) {
                $this->refuse($at, 'migration.no_difference', \sprintf('The field "%s" is as it was. A field that stays is copied.', $path));
            } elseif (isset($kinds[$path])) {
                $this->refuse($at, 'migration.not_possible', \sprintf('The kind of "%s" changes with "cast" only. A computed value needs a field with another name.', $path));
            }
        }

        foreach ($this->steps as $index => $step) {
            $field = $step instanceof CastStep && $step->onError === OnError::Null ? $this->inNew($step->field->value)->field : null;

            if ($field !== null && ($field->required || self::isOfFiles($field))) {
                $this->refuse(JsonPointer::fromSegments(['steps', $index, 'cast', 'on_error']), 'migration.null_not_allowed', $field->required
                    ? \sprintf('The field "%s" always has a value, so it can only be "reject".', $field->name->value)
                    : 'A file is not dropped on the way. It can only be "reject".');
            }
        }
    }

    private static function isOfFiles(Field $field): bool
    {
        $field = $field instanceof ListField ? $field->of : $field;

        return $field instanceof FileField || ($field instanceof StructureField && array_any(iterator_to_array($field->fields), self::isOfFiles(...)));
    }

    private function missing(Difference $difference, string $message): void
    {
        $this->refuse(self::inDefinition($difference->at), 'migration.step_missing', $message);
    }

    private function impossible(Difference $difference, string $message): void
    {
        $this->refuse(self::inDefinition($difference->at), 'migration.not_possible', $message);
    }

    private static function inDefinition(JsonPointer $at): JsonPointer
    {
        return JsonPointer::fromSegments(['definition'])->join($at);
    }

    private function refuse(JsonPointer $at, string $code, string $message): void
    {
        $this->findings[] = new MappingError($at, $code, $message);
    }
}
