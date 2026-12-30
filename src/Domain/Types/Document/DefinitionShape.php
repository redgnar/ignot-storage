<?php

declare(strict_types=1);

namespace App\Domain\Types\Document;

use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldOfUnknownKind;
use App\Domain\Types\Field\Fields;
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
        try {
            $document = $source->data();
            // A number too large for a float is read as infinity, and only writing it back says so.
            json_encode($document, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return ErrorReport::of(new MappingError(JsonPointer::root(), 'source.malformed_json', $exception->getMessage()));
        }

        $report = $this->validator->validate($document, $this->envelope(TypeDefinition::class));

        return $document instanceof \stdClass ? $report->merge($this->fields($document, Field::KINDS)) : $report;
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

        $findings = $this->validator->validate($field, $this->schemas->generate($class ?? FieldOfUnknownKind::class));

        if ($class !== null) {
            return $findings;
        }

        return ErrorReport::of(new MappingError(
            JsonPointer::fromSegments(['kind']),
            'definition.unknown_kind',
            \sprintf('The kind of a field here is one of: %s.', implode(', ', array_keys($kinds))),
            $kind,
        ))->merge($findings);
    }

    /**
     * Everything but what a field looks like.
     *
     * @param class-string $class
     */
    private function envelope(string $class): Schema
    {
        /** @var array{'$defs': array<string, array<string, mixed>>} $document */
        $document = json_decode(json_encode($this->schemas->generate($class)->document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        unset($document['$defs'][strtr(Fields::class, '\\', '.')]['items']);

        return Schema::fromJson(json_encode($document, \JSON_THROW_ON_ERROR));
    }
}
