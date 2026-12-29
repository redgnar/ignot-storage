<?php

declare(strict_types=1);

namespace App\Domain\Types;

use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldOfUnknownKind;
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
        $this->mapper = MapperBuilder::create()->withValidator(TypeDefinition::class, new DefinitionRules())->build();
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

        if (!$result->isSuccess()) {
            throw new DefinitionNotValid($result->errors());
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
        $report = $this->validator->validate($document, self::envelope());

        if (!$document instanceof \stdClass || !\is_array($document->fields ?? null)) {
            return $report;
        }

        $findings = $report->errors;

        foreach (\array_slice($document->fields, 0, TypeDefinition::MAX_FIELDS) as $index => $field) {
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
        unset($field->kind);
        $findings = $this->validator->validate($field, $this->schemas->generate($class ?? FieldOfUnknownKind::class));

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
    public static function envelope(): Schema
    {
        return Schema::fromJson(json_encode([
            'type' => 'object',
            'required' => ['name', 'description', 'fields'],
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => Name::MAX_LENGTH, 'pattern' => Name::PATTERN],
                'description' => ['type' => 'string', 'maxLength' => Field::MAX_DESCRIPTION_LENGTH, 'pattern' => Field::DESCRIPTION_PATTERN],
                'fields' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TypeDefinition::MAX_FIELDS],
            ],
            'additionalProperties' => false,
        ], \JSON_THROW_ON_ERROR));
    }
}
