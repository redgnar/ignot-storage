<?php

declare(strict_types=1);

namespace App\UserInterface\Http\Documentation;

use App\Application\Migrations\DryRunReport;
use App\Application\Objects\ChangeOperation;
use App\Application\Objects\LeftReason;
use App\Application\Objects\ObjectReferrers;
use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\Document\AccessTokenRequestDocument;
use App\Domain\Access\Document\ProfileDocument;
use App\Domain\Access\Visibility;
use App\Domain\Migrations\Document\StepsDocument;
use App\Domain\Migrations\MigrationState;
use App\Domain\Objects\Document\WritesDocument;
use App\Domain\Objects\ObjectWrites;
use App\Domain\Types\Document\ListEntryNotation;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinition;
use Ingot\Schema\Schema;
use Ingot\SchemaGen\SchemaGenerator;
use Nelmio\ApiDocBundle\Describer\DescriberInterface;
use Nelmio\ApiDocBundle\Describer\ExternalDocDescriber;
use OpenApi\Annotations\OpenApi;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Takes the shape of a definition from the schemas a definition is judged by. */
#[AutoconfigureTag('nelmio_api_doc.describer', ['priority' => 100])]
final readonly class ComponentsDescriber implements DescriberInterface
{
    private const array NUMBER_OF_OBJECTS = ['type' => 'integer', 'description' => 'How many objects, however often it is in one.'];

    public function describe(OpenApi $api): void
    {
        new ExternalDocDescriber(['components' => [
            'schemas' => self::definition() + self::shapeOf(ProfileDocument::class) + self::shapeOf(AccessTokenRequestDocument::class) + self::steps() + self::namedObject() + ['Object' => self::object(), 'Revision' => self::revision(true), 'Restored' => self::restored(), 'RevisionSummary' => self::revision(false), 'AuditEntry' => self::auditEntry(), 'Problem' => self::problem(), 'Writes' => self::writes(), 'WrittenObjects' => self::writtenObjects(), 'Migration' => self::migration(), 'DryRunReport' => self::dryRunReport(), 'MigrationJob' => self::migrationJob(), 'FailedObject' => self::failedObject(), 'AffectedProfiles' => self::affectedProfiles(), 'Definitions' => self::definitions(), 'DefinitionsPlan' => self::definitionsPlan()],
            'responses' => ['Problem' => [
                'description' => 'The request was refused, and why.',
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
            ]],
        ]])->describe($api);
    }

    /** @return array<mixed> */
    private static function definitions(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'types' => ['type' => 'object', 'description' => 'By name, each as it is sent to define the type. Without "lookups", the type keeps those it has.', 'additionalProperties' => ['$ref' => '#/components/schemas/TypeDefinition']],
            'profiles' => ['type' => 'object', 'description' => 'By name, each as it is sent to save the profile.', 'additionalProperties' => ['$ref' => '#/components/schemas/ProfileDocument']],
            'migrations' => [
                'type' => 'object',
                'description' => 'By type, and then by names that begin with a number. Each is a migration as it is sent, or the definition that the next one starts from.',
                'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['oneOf' => [['$ref' => '#/components/schemas/Migration'], ['$ref' => '#/components/schemas/TypeDefinition']]]],
            ],
        ]];
    }

    /** @return array<mixed> */
    private static function definitionsPlan(): array
    {
        $names = ['type' => 'array', 'items' => ['type' => 'string']];
        $step = static fn(string $do, string $what, array $properties, string $description): array => [
            'type' => 'object',
            'description' => $description,
            'required' => ['do', $what, ...array_values(array_diff(array_keys($properties), ['definition', 'migration', ...$do === 'change' ? ['with'] : []]))],
            'properties' => ['do' => ['type' => 'string', 'enum' => [$do]], $what => ['type' => 'string']] + $properties,
        ];
        $profiles = ['description' => 'Those the store has now that open nothing of the type afterwards, or show more.'] + $names;
        $definition = ['definition' => ['$ref' => '#/components/schemas/TypeDefinition']];

        return ['type' => 'object', 'required' => ['steps', 'lookups', 'only_in_the_store', 'findings'], 'properties' => [
            'steps' => ['type' => 'array', 'description' => 'In their order. A "definition" is there when it is to be sent instead of the one in the document.', 'items' => ['oneOf' => [
                $step('define', 'type', $definition, 'POST /types'),
                $step('change', 'type', ['version' => ['type' => 'string', 'description' => 'The one that is changed.'], 'differences' => $names, 'profiles' => $profiles, 'with' => ['type' => 'string', 'description' => 'The file of "migrations" it is, when it is not that of the type.']] + $definition, 'PUT /types/{name}'),
                $step('migrate', 'type', [
                    'version' => ['type' => 'string', 'description' => 'The one that is migrated.'],
                    'with' => ['type' => ['string', 'null'], 'description' => 'The file it is, null when the definition alone says everything.'],
                    'differences' => $names,
                    'profiles' => $profiles,
                    'can_be_tried' => ['type' => 'boolean', 'description' => 'Whether a dry run is possible now, before the other steps.'],
                    'migration' => ['$ref' => '#/components/schemas/Migration'],
                ], 'POST /types/{name}/migrations. A "migration" is there when it is to be sent instead of the file.'),
                $step('wait', 'type', ['version' => ['type' => 'string', 'description' => 'The one that is migrated.'], 'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'The migration that runs already.']], 'GET /types/{name}/migrations/{id}'),
                $step('save', 'profile', ['revision' => ['type' => 'integer', 'description' => 'The one that is replaced, 0 when there is none.']], 'PUT /profiles/{name}'),
            ]]],
            'lookups' => ['type' => 'object', 'description' => 'Types whose documents have no "lookups".', 'required' => ['kept', 'lost'], 'properties' => ['kept' => ['description' => 'They keep those of the store.'] + $names, 'lost' => ['description' => 'Some of the store do not go with the fields any more.'] + $names]],
            'only_in_the_store' => ['type' => 'object', 'description' => 'What is not in the document. It stays.', 'required' => ['types', 'profiles'], 'properties' => ['types' => $names, 'profiles' => $names]],
            'findings' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['file', 'pointer', 'code', 'message'], 'properties' => ['file' => ['type' => 'string', 'example' => 'types/contract.json'], 'pointer' => ['type' => 'string'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string']]]],
        ]];
    }

    /** @return array<mixed> */
    private static function definition(): array
    {
        $schemas = self::components(new SchemaGenerator()->generate(TypeDefinition::class));
        $kinds = array_map(static fn(string $class): array => ['$ref' => '#/components/schemas/' . self::nameOf($class)], array_values(Field::SIMPLE_KINDS));

        // The generated schema would allow any field inside another.
        $schemas = array_replace_recursive($schemas, [
            'StructureField' => ['properties' => ['fields' => ['$ref' => '#/components/schemas/SimpleFields']]],
            'SimpleFields' => ['type' => 'array', 'items' => ['anyOf' => $kinds], 'maxItems' => Fields::MAX, 'minItems' => 1],
            'ListField' => ['properties' => ['of' => ['$ref' => '#/components/schemas/ListEntry']]],
            'ReferenceField' => ['properties' => ['to' => ['description' => 'Mandatory when a type is defined. Left out of an answer when that type does not exist for who reads.']]],
        ]);
        /** @var array{ReferenceField: array{required: list<string>}} $schemas */
        $schemas['ReferenceField']['required'] = array_values(array_diff($schemas['ReferenceField']['required'], ['to']));

        $entries = ['ListEntry' => ['anyOf' => self::entries($schemas)]];

        foreach (Field::KINDS as $class) {
            $schemas = array_replace_recursive($schemas, [self::nameOf($class) => ['properties' => ['masked' => ['type' => 'boolean', 'readOnly' => true, 'description' => 'True when who reads sees a part of the values at most, and can compare nothing with them.'], 'writable' => ['type' => 'boolean', 'readOnly' => true, 'description' => 'True when who reads can change the value.']]]]);
        }

        return $schemas + $entries;
    }

    /**
     * @param class-string $document
     *
     * @return array<mixed>
     */
    private static function shapeOf(string $document): array
    {
        return self::components(AccessDocuments::schemaOf($document));
    }

    /** @return array<mixed> by the short names of their classes */
    private static function components(Schema $generated): array
    {
        $definitions = self::encode(\is_object($generated->document) ? $generated->document->{'$defs'} : null);

        return self::decode((string) preg_replace(['~#/\$defs/[\w.]+\.~', '~"App\.[\w.]+\.(\w+)":~'], ['#/components/schemas/', '"$1":'], $definitions));
    }

    /**
     * @param array<mixed> $schemas
     *
     * @return list<array<mixed>>
     */
    private static function entries(array $schemas): array
    {
        $entries = [];

        foreach ([...array_values(Field::SIMPLE_KINDS), StructureField::class] as $class) {
            /** @var array{properties: array<string, mixed>, required: list<string>} $schema */
            $schema = $schemas[self::nameOf($class)];
            $schema['properties'] = array_diff_key($schema['properties'], array_flip(ListEntryNotation::LEFT_OUT));
            $schema['required'] = array_values(array_diff($schema['required'], ListEntryNotation::LEFT_OUT));
            $entries[] = $class === StructureField::class ? array_replace_recursive($schema, ['properties' => ['fields' => ['$ref' => '#/components/schemas/SimpleFields']]]) : $schema;
        }

        return $entries;
    }

    /** @param class-string $class */
    private static function nameOf(string $class): string
    {
        return new \ReflectionClass($class)->getShortName();
    }

    /** @return array<mixed> */
    private static function steps(): array
    {
        return array_replace_recursive(array_diff_key(self::shapeOf(StepsDocument::class), ['StepsDocument' => true]), ['StepDocument' => ['minProperties' => 1, 'maxProperties' => 1]]);
    }

    /** @return array<string, mixed> */
    private static function migration(): array
    {
        /** @var array{properties: array<string, mixed>, required: list<string>} $schema */
        $schema = self::shapeOf(StepsDocument::class)['StepsDocument'];
        $schema['properties'] = ['definition' => ['$ref' => '#/components/schemas/TypeDefinition']] + $schema['properties'];
        $schema['required'] = ['definition', ...$schema['required']];

        return $schema;
    }

    /** @return array<mixed> */
    private static function namedObject(): array
    {
        return array_intersect_key(self::shapeOf(WritesDocument::class), ['NamedObjectDocument' => true]);
    }

    /** @return array<string, mixed> */
    private static function writes(): array
    {
        $object = ['$ref' => '#/components/schemas/NamedObjectDocument'];
        /** @var array{properties: array<string, mixed>, required: list<string>, ...<string, mixed>} $put */
        $put = self::namedObject()['NamedObjectDocument'];
        $put['properties']['content'] = ['type' => 'object', 'additionalProperties' => true, 'description' => 'The whole content, as it would be put alone.'];
        $put['required'][] = 'content';

        return ['type' => 'object', 'required' => ['writes'], 'additionalProperties' => false, 'properties' => ['writes' => [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => ObjectWrites::MAX,
            'description' => 'They are saved in this order.',
            'items' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => 1, 'additionalProperties' => false, 'properties' => ['put' => $put, 'delete' => $object]],
        ]]];
    }

    /** @return array<string, mixed> */
    private static function writtenObjects(): array
    {
        return ['type' => 'object', 'required' => ['writes'], 'properties' => ['writes' => self::listOf([
            'type' => ['type' => 'string'],
            'id' => ['type' => 'string', 'format' => 'uuid'],
            'revision' => ['type' => 'integer', 'description' => 'The one the object is at afterwards.'],
        ], 'The objects that were named, in the order of the request.')]];
    }

    /** @return array<string, mixed> */
    private static function dryRunReport(): array
    {
        $properties = [
            'looked_at' => ['type' => 'integer'],
            'more' => ['type' => 'boolean', 'description' => 'Whether there are objects it did not look at.'],
            'passed' => ['type' => 'integer'],
            'failed' => ['type' => 'integer'],
            'emptied' => self::emptied(),
            'findings' => self::listOf(['field' => ['type' => ['string', 'null'], 'description' => 'Its path in the new definition, null for the object as a whole.'], 'code' => ['type' => 'string'], 'objects' => self::NUMBER_OF_OBJECTS], 'What is wrong, the most frequent first.'),
            'failed_objects' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FailedObject'], 'description' => 'The first ' . DryRunReport::NAMED . ' that do not pass.'],
            'profiles' => ['$ref' => '#/components/schemas/AffectedProfiles'],
        ];

        return ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties];
    }

    /** @return array<string, mixed> */
    private static function failedObject(): array
    {
        $properties = [
            'id' => ['type' => 'string', 'format' => 'uuid'],
            'errors' => self::listOf(['pointer' => ['type' => 'string', 'description' => 'A JSON Pointer into the new document of the object.'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string']], 'The first ' . DryRunReport::FINDINGS_OF_ONE . ' of its findings.'),
        ];

        return ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties];
    }

    /** @return array<string, mixed> */
    private static function migrationJob(): array
    {
        $moment = ['format' => 'date-time'];
        $properties = [
            'id' => ['type' => 'string', 'format' => 'uuid'],
            'state' => ['type' => 'string', 'enum' => array_column(MigrationState::cases(), 'value'), 'description' => 'It is "completing" while the indexes are built, and "blocked" when it can only be abandoned.'],
            'from' => ['type' => 'string', 'description' => 'The version the type has before it.'],
            'to' => ['type' => 'string', 'description' => 'The version the type has after it.'],
            'created_at' => ['type' => 'string'] + $moment,
            'ended_at' => ['type' => ['string', 'null'], 'description' => 'When it switched the type, or was abandoned.'] + $moment,
            'objects' => ['type' => ['integer', 'null'], 'description' => 'How many there are, null before it has begun.'],
            'copied' => ['type' => 'integer', 'description' => 'How many objects have their new content.'],
            'failed' => ['type' => 'integer', 'description' => 'How many objects do not pass.'],
            'emptied' => self::emptied(),
            'obstacle' => ['type' => ['string', 'null'], 'description' => 'Why it is blocked. Of one that is not, why the last run got no further: the next one tries it again.'],
        ];
        // The list of the migrations leaves it out.
        $profiles = ['profiles' => ['$ref' => '#/components/schemas/AffectedProfiles']];

        return ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties + $profiles];
    }

    /** @return array<string, mixed> */
    private static function affectedProfiles(): array
    {
        $seen = ['type' => 'string', 'enum' => array_column(Visibility::cases(), 'value')];

        return self::listOf([
            'name' => ['type' => 'string'],
            'findings' => self::listOf(['pointer' => ['type' => 'string', 'description' => 'A JSON Pointer into the profile.'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string']], 'Why it opens nothing of the type until it is corrected. Empty when it does.'),
            'shows_more' => self::listOf(['field' => ['type' => 'string', 'description' => 'Its path in the new definition.'], 'from' => $seen, 'to' => $seen, 'message' => ['type' => 'string', 'description' => 'What is seen of it before and after. From "mask" to "mask", it says what each of them leaves.']], 'What it begins to show, or to let somebody write. A field that is new was hidden before.'),
            'no_longer_writes' => self::listOf(['pointer' => ['type' => 'string', 'description' => 'A JSON Pointer into the profile.'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string']], 'Why what it allows cannot be done any more until it is corrected.'),
        ], 'The access profiles that open nothing of the type any more with the new definition, begin to show something, or cannot write any more.');
    }

    /** @return array<string, mixed> */
    private static function emptied(): array
    {
        return self::listOf(['field' => ['type' => 'string'], 'objects' => self::NUMBER_OF_OBJECTS], 'Fields left without a value although there was one: it does not fit and a step says "null", or nothing comes of what they are computed from. Only objects that pass count.');
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private static function listOf(array $properties, string $description): array
    {
        return ['type' => 'array', 'description' => $description, 'items' => ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties]];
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
        return ['type' => 'object', 'additionalProperties' => true, 'description' => 'The values, by the name of the field. Null for a field without one, an empty array for a list. An entry of a list leaves such fields out. With "select", an opened reference and a file are objects with their "id" and what was selected of them, and the objects that depend on this one are at the name of their type: "objects", and "next" for the list that goes on.'];
    }

    /** @return array<string, mixed> */
    private static function masked(): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'JSON Pointers into the content, to each value that is there and masked: null, or the part that is shown. Left out when there is none.'];
    }

    /** @return array<string, mixed> */
    private static function revision(bool $withContent): array
    {
        $number = ['revision' => ['type' => 'integer'], 'changed' => self::authorship(), 'restored_from' => ['type' => ['integer', 'null'], 'description' => 'The revision whose content was restored.']];
        $properties = $withContent ? ['id' => ['type' => 'string', 'format' => 'uuid']] + $number + ['has_migrated' => ['type' => 'boolean', 'description' => 'Whether "content=migrated" gives what a migration of the type made of this content.'], 'content' => ['type' => ['object', 'null'], 'additionalProperties' => true, 'description' => 'As in an object. Null when the change deleted the object, or when it was erased.'], 'masked' => self::masked()] : $number + ['has_content' => ['type' => 'boolean', 'description' => 'Whether it still has its content.']];

        return ['type' => 'object', 'required' => array_values(array_diff(array_keys($properties), ['masked'])), 'properties' => $properties];
    }

    /** @return array<string, mixed> */
    private static function restored(): array
    {
        $text = ['type' => 'string'];

        return ['type' => 'object', 'required' => ['not_restored'], 'properties' => ['not_restored' => [
            'type' => 'array',
            'description' => 'What the last deletion of the object did to others, and nobody has undone. One entry for each type and reason.',
            'items' => ['type' => 'object', 'required' => ['code', 'message'], 'properties' => [
                'type' => $text + ['description' => 'Left out, like the ids, when it is not known what the deletion did.'],
                'ids' => ['type' => 'array', 'items' => $text + ['format' => 'uuid']],
                'code' => $text + ['enum' => array_column(LeftReason::cases(), 'value')],
                'message' => $text,
            ]],
        ]]];
    }

    /** @return array<string, mixed> */
    private static function auditEntry(): array
    {
        $properties = [
            'change' => ['type' => 'integer', 'description' => 'The number of the change, among those of the whole type.'],
            'operation' => ['type' => 'string', 'enum' => array_column(ChangeOperation::cases(), 'value')],
            'revision' => ['type' => 'integer', 'description' => 'The revision the object was at after the change.'],
            'changed' => self::authorship(),
            'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The fields that got another value, or lost it, as far as who reads can see them.'],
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
                'masked' => self::masked(),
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
                        'pointer' => $text + ['description' => 'A JSON Pointer to what is wrong in the body, or in the content of the revision to restore.'],
                        'parameter' => $text + ['description' => 'The parameter of the path or of the query that is wrong.'],
                        'header' => $text + ['description' => 'The header that is wrong.'],
                        'part' => $text + ['description' => 'The part of the form that is wrong.'],
                        'type' => $text + ['description' => 'The type of the objects that are in the way, or of the one that cannot be restored.'],
                        'id' => $text + ['format' => 'uuid', 'description' => 'The object that cannot be restored, when several are restored together.'],
                        'field' => $text + ['description' => 'The field with which they point at the object.'],
                        'ids' => ['type' => 'array', 'items' => $text + ['format' => 'uuid'], 'description' => 'The first ' . ObjectReferrers::NAMED . ' of them, or of those that share a value that would be unique, or the one that has it.'],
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
