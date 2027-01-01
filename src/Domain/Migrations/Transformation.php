<?php

declare(strict_types=1);

namespace App\Domain\Migrations;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Change\FieldOrigins;
use App\Domain\Types\Change\PlacedField;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValue;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\SimpleValue;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;

/** Makes a document of the new definition out of one object, and lets it be read like one that somebody sent. */
final class Transformation
{
    /** @var array<string, MappingError> by their pointers */
    private array $findings = [];

    /** @var array<string, FieldPath> */
    private array $emptied = [];

    /**
     * @param array<string, OnError> $casts by the new paths of the fields
     * @param array<string, Formula> $formulas by the new paths of the fields
     */
    private function __construct(
        private readonly FieldOrigins $origins,
        private readonly array $casts,
        private readonly array $formulas,
    ) {}

    /**
     * @param array<string, OnError> $casts by the new paths of the fields
     * @param array<string, Formula> $formulas by the new paths of the fields
     */
    public static function of(ObjectContent $former, Fields $new, FieldOrigins $origins, array $casts, array $formulas): MigratedObject
    {
        $transformation = new self($origins, $casts, $formulas);
        $document = $transformation->members($new, '', JsonPointer::root(), new FormerValues($former));
        $json = self::encode($document);
        $findings = [];

        try {
            $content = ObjectContentParser::parse($new, $json);

            if (\strlen($json) > ObjectContent::MAX_BYTES) {
                throw self::tooLarge();
            }
        } catch (ObjectNotValid $refusal) {
            $content = null;
            // What could not be computed is missing too, and is told once.
            $findings = array_filter($refusal->findings->errors, static fn(MappingError $one): bool => !isset($transformation->findings[$one->pointer->toString()]));
        }

        $findings = ErrorReport::of(...\array_slice([...array_values($transformation->findings), ...$findings], 0, ObjectContentParser::MAX_FINDINGS));

        return new MigratedObject($findings->isEmpty() ? $content : null, $findings, \strlen($json), ...$transformation->emptied);
    }

    private function members(Fields $fields, string $within, JsonPointer $at, FormerValues $values): \stdClass
    {
        $members = [];

        foreach ($fields as $field) {
            $name = $field->name->value;
            $path = new FieldPath($within . $name);
            $value = $field instanceof StructureField
                ? $this->structure($field, $path, $at->append($name), $values)
                : $this->value($field, $path, $at->append($name), $values);

            if ($value !== null) {
                $members[$name] = $value;
            }
        }

        return (object) $members;
    }

    private function structure(StructureField $field, FieldPath $path, JsonPointer $at, FormerValues $values): ?\stdClass
    {
        if ($this->isThere($field, $path, $values)) {
            return $this->members($field->fields, $path->value . '.', $at, $values);
        }

        foreach ($field->fields as $inner) {
            $this->cameToNothing(new FieldPath($path->value . '.' . $inner->name->value), $values);
        }

        return null;
    }

    /** What is computed alone makes no structure for an object that had none, unless nothing else ever gives it a value. */
    private function isThere(StructureField $field, FieldPath $path, FormerValues $values): bool
    {
        $origin = $this->origins->of($path);
        $sources = $origin === null ? [] : [$origin];

        foreach ($field->fields as $inner) {
            $source = $this->origins->of(new FieldPath($path->value . '.' . $inner->name->value));

            if ($source !== null) {
                $sources[] = $source;
            }
        }

        return $field->required || $sources === [] || array_any($sources, static fn(PlacedField $source): bool => $values->of($source) !== null);
    }

    private function value(Field $field, FieldPath $path, JsonPointer $at, FormerValues $values): mixed
    {
        if ($field instanceof SimpleField && isset($this->formulas[$path->value])) {
            return $this->computed($this->formulas[$path->value], $path, $at, $values);
        }

        $origin = $this->origins->of($path);
        $former = $origin === null ? null : $values->of($origin);

        if ($former === null) {
            return null;
        }

        $value = $this->carried($former, $field, $path, $at, $values);

        if (($this->casts[$path->value] ?? null) !== OnError::Null || self::fits($value, $field)) {
            return $value;
        }

        $this->emptied[$path->value] = $path;

        return null;
    }

    private function carried(FieldValue $former, Field $field, FieldPath $path, JsonPointer $at, FormerValues $values): mixed
    {
        if ($field instanceof ListField) {
            $entries = [];

            foreach ($former instanceof ListValue ? $former->entries : [$former] as $index => $entry) {
                $entries[] = $field->of instanceof StructureField
                    ? $this->members($field->of->fields, $path->value . '.', $at->append($index), $values->entry($entry))
                    : $this->carried($entry, $field->of, $path, $at, $values);
            }

            return $entries;
        }

        if (!$former instanceof SimpleValue) {
            throw new \LogicException('The steps allow no such change of kind.');
        }

        return KindCast::convert($former, $field);
    }

    /** Otherwise it would not be seen that values are lost in it. */
    private function cameToNothing(FieldPath $path, FormerValues $values): void
    {
        if (isset($this->formulas[$path->value]) && $this->formulas[$path->value]->hasSource($values)) {
            $this->emptied[$path->value] = $path;
        }
    }

    private function computed(Formula $formula, FieldPath $path, JsonPointer $at, FormerValues $values): string|int|float|bool|null
    {
        try {
            $computed = $formula->compute($values);
        } catch (ValueNotValid $refusal) {
            $this->findings[$at->toString()] = new MappingError($at, 'migration.not_computed', $refusal->getMessage());

            return null;
        }

        if ($computed === null) {
            $this->cameToNothing($path, $values);

            return null;
        }

        return $computed->value;
    }

    private static function fits(mixed $value, Field $field): bool
    {
        // What is in its entries has steps of its own, so only their number is left.
        if ($field instanceof ListField && $field->of instanceof StructureField) {
            return \is_array($value) && \count($value) <= $field->maxItems->value;
        }

        try {
            ObjectContentParser::parse(new Fields($field), self::encode((object) [$field->name->value => $value]));

            return true;
        } catch (ObjectNotValid) {
            return false;
        }
    }

    private static function tooLarge(): ObjectNotValid
    {
        return new ObjectNotValid(ErrorReport::of(new MappingError(JsonPointer::root(), 'object.too_large', \sprintf('An object has at most %d bytes.', ObjectContent::MAX_BYTES))));
    }

    private static function encode(\stdClass $document): string
    {
        return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_LINE_TERMINATORS | \JSON_UNESCAPED_SLASHES);
    }
}
