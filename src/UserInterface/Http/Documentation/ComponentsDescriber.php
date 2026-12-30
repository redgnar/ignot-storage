<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Documentation;

use App\Application\Objects\ChangeOperation;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinition;
use Ingot\SchemaGen\SchemaGenerator;
use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\Describer\ExternalDocDescriber;
use OpenApi\Annotations\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Takes the shape of a definition from the schemas a definition is judged by. */
#[AutoconfigureTag('nelmio_api_doc.describer', ['priority' => 100])]
final readonly class ComponentsDescriber implements DescriberInterface
{
    public function describe(OpenApi $api): void
    {
        new ExternalDocDescriber(['components' => [
            'schemas' => self::definition() + ['Object' => self::object(), 'Revision' => self::revision(true), 'RevisionSummary' => self::revision(false), 'AuditEntry' => self::auditEntry(), 'Problem' => self::problem()],
            'responses' => ['Problem' => [
                'description' => 'The request was refused, and why.',
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
            ]],
        ]])->describe($api);
    }

    /** @return array<mixed> */
    private static function definition(): array
    {
        $generated = new SchemaGenerator()->generate(TypeDefinition::class)->document;
        $schemas = strtr(self::encode(\is_object($generated) ? $generated->{'$defs'} : null), [
            '#/$defs/App.Domain.Types.Field.' => '#/components/schemas/',
            '#/$defs/App.Domain.Types.Value.' => '#/components/schemas/',
            '#/$defs/App.Domain.Types.' => '#/components/schemas/',
            'App.Domain.Types.Field.' => '',
            'App.Domain.Types.Value.' => '',
            'App.Domain.Types.' => '',
        ]);

        $schemas = self::decode($schemas);
        // The generated schema would allow a structure in a structure.
        $kinds = array_map(static fn(string $class): array => ['$ref' => '#/components/schemas/' . new \ReflectionClass($class)->getShortName()], array_values(Field::SIMPLE_KINDS));

        return array_replace_recursive($schemas, [
            'StructureField' => ['properties' => ['fields' => ['$ref' => '#/components/schemas/SimpleFields']]],
            'SimpleFields' => ['type' => 'array', 'items' => ['anyOf' => $kinds], 'maxItems' => Fields::MAX, 'minItems' => 1],
        ]);
    }

    /** @return array<string, mixed> */
    private static function authorship(): array
    {
        return [
            'type' => 'object',
            'required' => ['at', 'by'],
            'properties' => ['at' => ['type' => 'string', 'format' => 'date-time'], 'by' => ['type' => 'string']],
        ];
    }

    /** @return array<string, mixed> */
    private static function content(): array
    {
        return ['type' => 'object', 'description' => 'The values, by the name of the field. Null for a field without one.'];
    }

    /** @return array<string, mixed> */
    private static function revision(bool $withContent): array
    {
        $number = ['revision' => ['type' => 'integer'], 'changed' => self::authorship(), 'restored_from' => ['type' => ['integer', 'null'], 'description' => 'The revision whose content was restored.']];
        $properties = $withContent ? ['id' => ['type' => 'string', 'format' => 'uuid']] + $number + ['content' => self::content()] : $number;

        return ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties];
    }

    /** @return array<string, mixed> */
    private static function auditEntry(): array
    {
        $properties = [
            'change' => ['type' => 'integer', 'description' => 'The number of the change, among those of the whole type.'],
            'operation' => ['type' => 'string', 'enum' => array_column(ChangeOperation::cases(), 'value')],
            'revision' => ['type' => 'integer', 'description' => 'The revision the object was at after the change.'],
            'changed' => self::authorship(),
            'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The fields that got another value, or lost it.'],
        ];

        return ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties];
    }

    /** @return array<string, mixed> */
    private static function object(): array
    {
        return [
            'type' => 'object',
            'required' => ['id', 'revision', 'created', 'changed', 'content'],
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'revision' => ['type' => 'integer', 'description' => 'Grows with every change of the object.'],
                'created' => self::authorship(),
                'changed' => self::authorship(),
                'content' => self::content(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function problem(): array
    {
        $text = ['type' => 'string'];

        return [
            'type' => 'object',
            'required' => ['status', 'title', 'detail'],
            'properties' => [
                'status' => ['type' => 'integer'],
                'title' => $text,
                'detail' => $text,
                'errors' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'required' => ['code', 'message'],
                    'properties' => [
                        'pointer' => $text + ['description' => 'A JSON Pointer to what is wrong in the body.'],
                        'parameter' => $text + ['description' => 'The parameter of the path or of the query that is wrong.'],
                        'header' => $text + ['description' => 'The header that is wrong.'],
                        'code' => $text,
                        'message' => $text,
                    ],
                ]],
            ],
        ];
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /** @return array<mixed> */
    private static function decode(string $json): array
    {
        return (array) json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }
}
