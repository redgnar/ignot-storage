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
        if ($former instanceof StructureField) {
            $this->structure($former, $new, $at, $path);
        } elseif ($former instanceof ListField) {
            $this->list($former, $new, $at, $path);
        } else {
            $this->simple($former, $new, $at, $path);
        }
    }

    private function structure(StructureField $former, Field $new, JsonPointer $at, FieldPath $path): void
    {
        if ($new instanceof StructureField) {
            $this->fields($former->fields, $new->fields, $at->append('fields'), $path->value . '.');
        } else {
            $this->add(DifferenceKind::Kind, $at->append('kind'), $path);
        }
    }

    private function list(ListField $former, Field $new, JsonPointer $at, FieldPath $path): void
    {
        if ($new instanceof ListField) {
            $this->limit($former->maxItems->value, $new->maxItems->value, true, $at->append('max_items'), $path);
            $this->kind($former->of, $new->of, $at->append('of'), $path);
        } else {
            $this->add(DifferenceKind::Kind, $at->append('kind'), $path);
        }
    }

    private function simple(Field $former, Field $new, JsonPointer $at, FieldPath $path): void
    {
        if ($former::class !== $new::class) {
            $this->add(DifferenceKind::Kind, $at->append('kind'), $path);

            return;
        }

        $before = self::settings($former);

        foreach (self::settings($new) as $member => [$value, $kind]) {
            $this->differ($before[$member][0], $value, $kind, $at->append($member), $path);
        }

        $before = self::limits($former);

        foreach (self::limits($new) as $member => [$value, $isHighest]) {
            $this->limit($before[$member][0], $value, $isHighest, $at->append($member), $path);
        }

        $before = self::allowed($former);

        foreach (self::allowed($new) as $member => $values) {
            $this->allowedValues($before[$member], $values, $at->append($member), $path);
        }
    }

    /** @return array<string, array{int|string|bool, DifferenceKind}> each with what it is when it differs */
    private static function settings(Field $field): array
    {
        return ($field instanceof SimpleField ? ['filterable' => [$field->filterable, DifferenceKind::Filterable]] : []) + match (true) {
            $field instanceof DecimalField => ['precision' => [$field->precision->value, DifferenceKind::Digits], 'scale' => [$field->scale->value, DifferenceKind::Digits]],
            $field instanceof ReferenceField => ['to' => [$field->to->value, DifferenceKind::Target], 'on_delete' => [$field->onDelete->value, DifferenceKind::OnDelete]],
            default => [],
        };
    }

    /** @return array<string, array{int|float|string|bool|null, bool}> each with whether it is the highest one */
    private static function limits(Field $field): array
    {
        return match (true) {
            $field instanceof TextField => ['max_length' => [$field->maxLength->value, true], 'min_length' => [$field->minLength->value, false]],
            $field instanceof IntegerField, $field instanceof DateField, $field instanceof DateTimeField, $field instanceof DecimalField => ['min' => [$field->min?->value, false], 'max' => [$field->max?->value, true]],
            $field instanceof FileField => ['max_size' => [$field->maxSize->value, true]],
            default => [],
        };
    }

    /** @return array<string, array<string>> */
    private static function allowed(Field $field): array
    {
        return match (true) {
            $field instanceof ChoiceField => ['options' => array_map(static fn(ChoiceOption $option): string => $option->value, iterator_to_array($field->options))],
            $field instanceof FileField => ['media_types' => array_map(static fn(MediaType $type): string => $type->value, iterator_to_array($field->mediaTypes))],
            default => [],
        };
    }

    private function limit(int|float|string|bool|null $former, int|float|string|bool|null $new, bool $isHighest, JsonPointer $at, FieldPath $path): void
    {
        $isWider = match (true) {
            $new === null => true,
            $former === null => false,
            default => ($isHighest ? max($former, $new) : min($former, $new)) === $new,
        };
        $this->differ($former, $new, $isWider ? DifferenceKind::WiderLimit : DifferenceKind::NarrowerLimit, $at, $path);
    }

    /**
     * @param array<string> $former none when every value is allowed
     * @param array<string> $new
     */
    private function allowedValues(array $former, array $new, JsonPointer $at, FieldPath $path): void
    {
        $this->differ($former, $new, match (true) {
            $new === [] => DifferenceKind::WiderLimit,
            $former === [], array_diff($former, $new) !== [] => DifferenceKind::NarrowerLimit,
            array_diff($new, $former) !== [] => DifferenceKind::WiderLimit,
            default => DifferenceKind::Order,
        }, $at, $path);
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
