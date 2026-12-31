<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldOfUnknownKind;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinition;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Ingot\Schema\OpisSchemaValidator;
use Ingot\Schema\Schema;
use Ingot\SchemaGen\SchemaGenerator;
use Ingot\Source;

/** The one place that handles JSON nothing is known about yet. */
final readonly class DefinitionShape
{
    private OpisSchemaValidator $validator;

    private SchemaGenerator $schemas;

    public function __construct()
    {
        $this->validator = new OpisSchemaValidator();
        $this->schemas = new SchemaGenerator();
    }

    /**
     * Each field is judged on its own, by the schema of its kind: one schema for the whole
     * document would report the kinds as alternatives, and stop at the first level that failed.
     */
    public function check(Source $source): ErrorReport
    {
        $malformed = self::malformed($source);

        if ($malformed !== null) {
            return $malformed;
        }

        $document = $source->data();
        $report = $this->validator->validate($document, $this->envelope(TypeDefinition::class));

        return $document instanceof \stdClass ? $report->merge($this->fields($document, Field::KINDS)) : $report;
    }

    public function checkLookups(Source $source): ErrorReport
    {
        return self::malformed($source) ?? $this->validator->validate($source->data(), $this->schemas->generate(LookupsDocument::class));
    }

    private static function malformed(Source $source): ?ErrorReport
    {
        try {
            // A number too large for a float is read as infinity, and only writing it back says so.
            json_encode($source->data(), \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return ErrorReport::of(new MappingError(JsonPointer::root(), 'source.malformed_json', $exception->getMessage()));
        }

        return null;
    }

    /** @param array<string, class-string<Field>> $kinds */
    private function fields(\stdClass $holder, array $kinds): ErrorReport
    {
        $findings = [];

        foreach (\is_array($holder->fields ?? null) ? \array_slice($holder->fields, 0, Fields::MAX) : [] as $index => $field) {
            $at = JsonPointer::fromSegments(['fields', $index]);
            $report = $field instanceof \stdClass ? $this->field($field, $kinds) : $this->validator->validate($field, $this->schemas->generate(FieldOfUnknownKind::class));

            foreach ($report as $finding) {
                $findings[] = new MappingError($at->join($finding->pointer), $finding->code, $finding->message, $finding->input);
            }
        }

        return ErrorReport::of(...$findings);
    }

    /** @param array<string, class-string<Field>> $kinds */
    private function field(\stdClass $field, array $kinds): ErrorReport
    {
        $kind = $field->kind ?? null;
        $class = \is_string($kind) ? $kinds[$kind] ?? null : null;
        unset($field->kind);

        if ($class === StructureField::class) {
            return $this->validator->validate($field, $this->envelope($class))->merge($this->fields($field, Field::SIMPLE_KINDS));
        }

        if ($class === ListField::class) {
            return $this->validator->validate($field, $this->envelope($class))->merge($this->entry($field));
        }

        $findings = $this->validator->validate($field, $this->schemas->generate($class ?? FieldOfUnknownKind::class));

        if ($class !== null) {
            return $findings;
        }

        return ErrorReport::of(self::unknownKind($kinds, $kind))->merge($findings);
    }

    private function entry(\stdClass $list): ErrorReport
    {
        $entry = $list->of ?? null;

        if (!$entry instanceof \stdClass) {
            return ErrorReport::of();
        }

        $kinds = Field::SIMPLE_KINDS + ['structure' => StructureField::class];
        $kind = $entry->kind ?? null;
        $class = \is_string($kind) ? $kinds[$kind] ?? null : null;
        unset($entry->kind);
        $report = $class === null
            ? ErrorReport::of(self::unknownKind($kinds, $kind))
            : $this->validator->validate($entry, $this->envelope($class, ListEntryNotation::LEFT_OUT))->merge($this->fields($entry, Field::SIMPLE_KINDS));

        return ErrorReport::of(...array_map(
            static fn(MappingError $finding): MappingError => new MappingError(JsonPointer::fromSegments(['of'])->join($finding->pointer), $finding->code, $finding->message, $finding->input),
            $report->errors,
        ));
    }

    /** @param array<string, class-string<Field>> $kinds */
    private static function unknownKind(array $kinds, mixed $kind): MappingError
    {
        return new MappingError(
            JsonPointer::fromSegments(['kind']),
            'definition.unknown_kind',
            \sprintf('The kind of a field here is one of: %s.', implode(', ', array_keys($kinds))),
            $kind,
        );
    }

    /**
     * Everything but what the fields inside look like.
     *
     * @param class-string $class
     * @param list<string> $without members it has not
     */
    private function envelope(string $class, array $without = []): Schema
    {
        $name = strtr($class, '\\', '.');
        /** @var array{'$defs': array<string, array<string, mixed>>} $document */
        $document = json_decode(json_encode($this->schemas->generate($class)->document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        unset($document['$defs'][strtr(Fields::class, '\\', '.')]['items']);
        $document['$defs'][strtr(Field::class, '\\', '.')] = ['type' => 'object'];
        /** @var array{properties: array<string, mixed>, required: list<string>} $shape */
        $shape = $document['$defs'][$name];
        $shape['properties'] = array_diff_key($shape['properties'], array_flip($without));
        $shape['required'] = array_values(array_diff($shape['required'], $without));
        $document['$defs'][$name] = $shape;

        return Schema::fromJson(json_encode($document, \JSON_THROW_ON_ERROR));
    }
}
