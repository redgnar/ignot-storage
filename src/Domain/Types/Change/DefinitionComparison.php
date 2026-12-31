<?php

declare(strict_types=1);

namespace App\Domain\Types\Change;

use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\TypeDefinition;
use Ingot\JsonPointer;

/** Finds every difference between two definitions of a type. A field is the same one when it has the same name in the same place. */
final class DefinitionComparison
{
    /** @var list<Difference> */
    private array $differences = [];

    private function __construct() {}

    public static function of(TypeDefinition $former, TypeDefinition $new): Differences
    {
        $comparison = new self();
        $comparison->definition($former, $new);

        return new Differences(...$comparison->differences);
    }

    private function definition(TypeDefinition $former, TypeDefinition $new): void
    {
        $root = JsonPointer::root();
        $this->differ($former->description->value, $new->description->value, DifferenceKind::Description, $root->append('description'));
        $this->differ($former->versioned, $new->versioned, DifferenceKind::Option, $root->append('versioned'));
        $this->differ($former->audited, $new->audited, DifferenceKind::Option, $root->append('audited'));
        $this->differ($former->erasable, $new->erasable, DifferenceKind::Option, $root->append('erasable'));
        $this->fields($former->fields, $new->fields, $root->append('fields'));

        if (!$former->withLookups($new->lookups)->equals($former)) {
            $this->add(DifferenceKind::Lookups, $root->append('lookups'), null);
        }
    }

    /** @param string $within what the name of a field follows in its path */
    private function fields(Fields $former, Fields $new, JsonPointer $at, string $within = ''): void
    {
        $before = self::byName($former);
        $now = self::byName($new);

        foreach ($new as $index => $field) {
            $place = $at->append($index);
            $path = new FieldPath($within . $field->name->value);

            if (isset($before[$field->name->value])) {
                $this->field($before[$field->name->value], $field, $place, $path);
            } elseif ($field->required) {
                $this->add(DifferenceKind::RequiredField, $place->append('required'), $path);
            } else {
                $this->add(DifferenceKind::Field, $place, $path);
            }
        }

        foreach (array_diff_key($before, $now) as $name => $removed) {
            $this->add(DifferenceKind::Removal, $at, new FieldPath($within . $name));
        }

        if (array_keys(array_intersect_key($before, $now)) !== array_keys(array_intersect_key($now, $before))) {
            $this->add(DifferenceKind::Order, $at, $within === '' ? null : new FieldPath(rtrim($within, '.')));
        }
    }

    private function field(Field $former, Field $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former->classification->value, $new->classification->value, DifferenceKind::Classification, $at->append('classification'), $path);
        $this->differ($former->description->value, $new->description->value, DifferenceKind::Description, $at->append('description'), $path);
        $this->differ($former->required, $new->required, $new->required ? DifferenceKind::Required : DifferenceKind::Optional, $at->append('required'), $path);
        $this->kind($former, $new, $at, $path);
    }

    /** What the kind of a field has, which is all that an entry of a list has. */
    private function kind(Field $former, Field $new, JsonPointer $at, FieldPath $path): void
    {
        if ($former::class !== $new::class) {
            $this->add(DifferenceKind::Kind, $at->append('kind'), $path);

            return;
        }

        if ($former instanceof SimpleField && $new instanceof SimpleField) {
            $this->differ($former->filterable, $new->filterable, DifferenceKind::Filterable, $at->append('filterable'), $path);
        }

        match (true) {
            $former instanceof TextField && $new instanceof TextField => $this->text($former, $new, $at, $path),
            $former instanceof IntegerField && $new instanceof IntegerField,
            $former instanceof DateField && $new instanceof DateField,
            $former instanceof DateTimeField && $new instanceof DateTimeField => $this->range($former, $new, $at, $path),
            $former instanceof DecimalField && $new instanceof DecimalField => $this->decimal($former, $new, $at, $path),
            $former instanceof ChoiceField && $new instanceof ChoiceField => $this->options($former, $new, $at, $path),
            $former instanceof ReferenceField && $new instanceof ReferenceField => $this->reference($former, $new, $at, $path),
            $former instanceof FileField && $new instanceof FileField => $this->file($former, $new, $at, $path),
            $former instanceof StructureField && $new instanceof StructureField => $this->fields($former->fields, $new->fields, $at->append('fields'), $path->value . '.'),
            $former instanceof ListField && $new instanceof ListField => $this->list($former, $new, $at, $path),
            default => null,
        };
    }

    private function text(TextField $former, TextField $new, JsonPointer $at, FieldPath $path): void
    {
        $this->highest($former->maxLength->value, $new->maxLength->value, $at->append('max_length'), $path);
        $this->lowest($former->minLength->value, $new->minLength->value, $at->append('min_length'), $path);
    }

    private function range(IntegerField|DateField|DateTimeField|DecimalField $former, IntegerField|DateField|DateTimeField|DecimalField $new, JsonPointer $at, FieldPath $path): void
    {
        $this->lowest($former->min?->value, $new->min?->value, $at->append('min'), $path);
        $this->highest($former->max?->value, $new->max?->value, $at->append('max'), $path);
    }

    private function decimal(DecimalField $former, DecimalField $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former->precision->value, $new->precision->value, DifferenceKind::Digits, $at->append('precision'), $path);
        $this->differ($former->scale->value, $new->scale->value, DifferenceKind::Digits, $at->append('scale'), $path);
        $this->range($former, $new, $at, $path);
    }

    private function options(ChoiceField $former, ChoiceField $new, JsonPointer $at, FieldPath $path): void
    {
        $values = static fn(ChoiceField $field): array => array_map(static fn(ChoiceOption $option): string => $option->value, iterator_to_array($field->options, false));
        $this->allowed($values($former), $values($new), $at->append('options'), $path);
    }

    private function reference(ReferenceField $former, ReferenceField $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former->to->value, $new->to->value, DifferenceKind::Target, $at->append('to'), $path);
        $this->differ($former->onDelete, $new->onDelete, DifferenceKind::OnDelete, $at->append('on_delete'), $path);
    }

    private function file(FileField $former, FileField $new, JsonPointer $at, FieldPath $path): void
    {
        $values = static fn(FileField $field): array => array_map(static fn(MediaType $type): string => $type->value, iterator_to_array($field->mediaTypes, false));
        [$before, $now] = [$values($former), $values($new)];
        $place = $at->append('media_types');

        // Without any named, every one is allowed.
        if ($before !== [] && $now !== []) {
            $this->allowed($before, $now, $place, $path);
        } elseif ($before !== $now) {
            $this->add($now === [] ? DifferenceKind::WiderLimit : DifferenceKind::NarrowerLimit, $place, $path);
        }

        $this->highest($former->maxSize->value, $new->maxSize->value, $at->append('max_size'), $path);
    }

    private function list(ListField $former, ListField $new, JsonPointer $at, FieldPath $path): void
    {
        $this->highest($former->maxItems->value, $new->maxItems->value, $at->append('max_items'), $path);
        $this->kind($former->of, $new->of, $at->append('of'), $path);
    }

    /**
     * @param list<string> $former
     * @param list<string> $new
     */
    private function allowed(array $former, array $new, JsonPointer $at, FieldPath $path): void
    {
        if ($former !== $new) {
            $this->add(match (true) {
                array_diff($former, $new) !== [] => DifferenceKind::NarrowerLimit,
                array_diff($new, $former) !== [] => DifferenceKind::WiderLimit,
                default => DifferenceKind::Order,
            }, $at, $path);
        }
    }

    private function lowest(int|float|string|bool|null $former, int|float|string|bool|null $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former, $new, $new === null || ($former !== null && $new < $former) ? DifferenceKind::WiderLimit : DifferenceKind::NarrowerLimit, $at, $path);
    }

    private function highest(int|float|string|bool|null $former, int|float|string|bool|null $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former, $new, $new === null || ($former !== null && $new > $former) ? DifferenceKind::WiderLimit : DifferenceKind::NarrowerLimit, $at, $path);
    }

    private function differ(mixed $former, mixed $new, DifferenceKind $kind, JsonPointer $at, ?FieldPath $path = null): void
    {
        if ($former !== $new) {
            $this->add($kind, $at, $path);
        }
    }

    private function add(DifferenceKind $kind, JsonPointer $at, ?FieldPath $path): void
    {
        $this->differences[] = new Difference($kind, $at, $path);
    }

    /** @return array<string, Field> */
    private static function byName(Fields $fields): array
    {
        $named = [];

        foreach ($fields as $field) {
            $named[$field->name->value] = $field;
        }

        return $named;
    }
}
