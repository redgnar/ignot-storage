<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldOfUnknownKind;
use App\Domain\Types\Field\Fields;
use Ingot\Error\ErrorReport;
use Ingot\Error\MappingError;
use Ingot\JsonPointer;
use Ingot\MapperBuilder;
use Ingot\Schema\OpisSchemaValidator;
use Ingot\Schema\Schema;
use Ingot\SchemaGen\SchemaGenerator;
use Ingot\Source;
use Ingot\TreeMapper;

final class TypeDefinitionParser
{
    private readonly TreeMapper $mapper;

    private readonly OpisSchemaValidator $validator;

    private readonly SchemaGenerator $schemas;

    public function __construct()
    {
        $this->mapper = MapperBuilder::create()->build();
        $this->validator = new OpisSchemaValidator();
        $this->schemas = new SchemaGenerator();
    }

    /** @throws DefinitionNotValid */
    public function parse(string $json): TypeDefinition
    {
        $source = Source::json($json);

        try {
            $document = $source->data();
            // A number too large for a float is read as infinity, and only writing it back says so.
            json_encode($document, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DefinitionNotValid(ErrorReport::of(new MappingError(JsonPointer::root(), 'source.malformed_json', $exception->getMessage())));
        }

        $findings = $this->shape($document);

        if (!$findings->isEmpty()) {
            throw new DefinitionNotValid($findings);
        }

        $result = $this->mapper->tryMap(TypeDefinition::class, $source);

        // An object that refused to be built names one thing wrong; the rules name every one.
        $mistyped = array_filter($result->errors()->errors, static fn(MappingError $error): bool => $error->code !== 'mapping.constructor');
        $findings = $mistyped === [] && $document instanceof \stdClass ? DefinitionRules::check($document) : ErrorReport::of(...$mistyped);

        if (!$findings->isEmpty()) {
            throw new DefinitionNotValid($findings);
        }

        return $result->value();
    }

    /** The shortest document that parse() reads back as the same definition. */
    public function write(TypeDefinition $definition): string
    {
        return json_encode($this->mapper->normalize($definition), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Each field is judged on its own, by the schema of its kind: one schema for the whole
     * document would report the kinds as alternatives, and stop at the first level that failed.
     */
    private function shape(mixed $document): ErrorReport
    {
        $report = $this->validator->validate($document, $this->envelope());

        if (!$document instanceof \stdClass || !\is_array($document->fields ?? null)) {
            return $report;
        }

        $findings = $report->errors;

        foreach (\array_slice($document->fields, 0, Fields::MAX) as $index => $field) {
            $at = JsonPointer::fromSegments(['fields', $index]);

            foreach ($this->field($field) as $finding) {
                $findings[] = new MappingError($at->join($finding->pointer), $finding->code, $finding->message, $finding->input);
            }
        }

        return ErrorReport::of(...$findings);
    }

    private function field(mixed $field): ErrorReport
    {
        if (!$field instanceof \stdClass) {
            return $this->validator->validate($field, $this->schemas->generate(FieldOfUnknownKind::class));
        }

        $kind = $field->kind ?? null;
        $class = \is_string($kind) ? Field::KINDS[$kind] ?? null : null;
        $rest = clone $field;
        unset($rest->kind);
        $findings = $this->validator->validate($rest, $this->schemas->generate($class ?? FieldOfUnknownKind::class));

        if ($class !== null) {
            return $findings;
        }

        return ErrorReport::of(new MappingError(
            JsonPointer::fromSegments(['kind']),
            'definition.unknown_kind',
            \sprintf('The kind of a field is one of: %s.', implode(', ', array_keys(Field::KINDS))),
            $kind,
        ))->merge($findings);
    }

    /** Everything but what a field looks like. */
    private function envelope(): Schema
    {
        /** @var array{'$defs': array<string, array<string, mixed>>} $document */
        $document = json_decode(json_encode($this->schemas->generate(TypeDefinition::class)->document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        unset($document['$defs'][strtr(Fields::class, '\\', '.')]['items']);

        return Schema::fromJson(json_encode($document, \JSON_THROW_ON_ERROR));
    }
}
