<?php

declare(strict_types=1);

namespace App\Tests\UserInterface\Http\Types;

use App\Application\Access\VisibleType;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeId;
use App\UserInterface\Http\Types\VisibleSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VisibleSchemaTest extends TestCase
{
    /** Each kind: more about the field, a value that is there, and what a mask leaves of it. */
    private const array KINDS = [
        'text' => ['"min_length": 2, "max_length": 20', '{"type":"string","minLength":2,"maxLength":20}', '{"type":["string","null"],"pattern":"^…[\\\\s\\\\S]{4}$"}'],
        'integer' => ['"min": 0, "max": 9', '{"type":"integer","minimum":0,"maximum":9}', '{"type":"null"}'],
        'decimal' => ['"precision": 5, "scale": 2, "min": 0.5', '{"type":"number","minimum":0.5}', '{"type":"null"}'],
        'date' => ['"min": "2026-01-01"', '{"type":"string","format":"date"}', '{"type":"string","pattern":"^[0-9]{4}$"}'],
        'datetime' => ['', '{"type":"string","format":"date-time"}', '{"type":"null"}'],
        'boolean' => ['', '{"type":"boolean"}', '{"type":"null"}'],
        'choice' => ['"options": ["open", "closed"]', '{"type":"string","enum":["open","closed"]}', '{"type":"null"}'],
        'external_address' => ['', '{"type":"string","maxLength":2048}', '{"type":"null"}'],
        'reference' => ['"to": "unit"', '{"type":"string","format":"uuid"}', '{"type":"null"}'],
        'file' => ['', '{"type":"string","format":"uuid"}', '{"type":"null"}'],
        'structure' => ['"fields": [{"name": "level", "kind": "integer", "classification": "public", "description": "Inside.", "required": true}]', '{"type":"object","properties":{"level":{"type":"integer","description":"Inside."}},"required":["level"]}', '{"type":"null"}'],
        'list' => ['"max_items": 3, "of": {"kind": "boolean"}', '{"type":"array","items":{"type":"boolean"},"minItems":1,"maxItems":3}', '{"type":"null"}'],
    ];

    /** @param string $value the schema of a value that is there */
    #[DataProvider('kinds')]
    public function testAFieldOfEveryKindHasASchema(string $kind, string $about, string $value, string $masked): void
    {
        // WHEN
        $required = self::schemaOf($kind, $about, true);

        // THEN
        self::assertJsonStringEqualsJsonString(substr($value, 0, -1) . ',"description":"A field."}', $required);
        self::assertJsonStringEqualsJsonString(substr($masked, 0, -1) . ',"description":"A field."}', self::schemaOf($kind, $about, true, static fn(Field $field): Field => new MaskedField($field)));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function kinds(): iterable
    {
        foreach (array_keys(Field::KINDS) as $kind) {
            yield $kind => [$kind, ...self::KINDS[$kind]];
        }
    }

    public function testWhatCanBeEmptyCanBeNull(): void
    {
        self::assertStringContainsString('{"type":["integer","null"],"description"', self::schemaOf('integer', '', false));
        self::assertStringContainsString('{"type":["string","null"],"enum":["open",null],"description"', self::schemaOf('choice', '"options": ["open"]', false));
        self::assertStringContainsString('"type":["object","null"]', self::schemaOf('structure', self::KINDS['structure'][0], false));
        self::assertStringContainsString('{"type":["string","null"],"pattern":"^[0-9]{4}$"', self::schemaOf('date', '', false, static fn(Field $field): Field => new MaskedField($field)));
    }

    public function testAFieldThatIsGoingAwaySaysSoAlsoBehindAMask(): void
    {
        // GIVEN
        $deprecated = '"deprecated": "Use b."';

        // THEN
        foreach ([null, static fn(Field $field): Field => new MaskedField($field)] as $seen) {
            self::assertStringEndsWith('"description":"A field. Deprecated: Use b.","deprecated":true}', self::schemaOf('integer', $deprecated, true, $seen));
        }
    }

    public function testAListIsNeverNull(): void
    {
        self::assertStringContainsString('{"type":"array","items":{"type":"boolean"},"maxItems":3,', self::schemaOf('list', self::KINDS['list'][0], false));
        self::assertStringContainsString('{"type":["array","null"],"maxItems":0,', self::schemaOf('list', self::KINDS['list'][0], false, static fn(Field $field): Field => new MaskedField($field)));
    }

    public function testOfALongTextAMaskAlwaysLeavesSomething(): void
    {
        // GIVEN
        $mask = static fn(Field $field): Field => new MaskedField($field);

        // THEN
        self::assertStringContainsString('{"type":"string","pattern"', self::schemaOf('text', '"min_length": 8', true, $mask));
        self::assertStringContainsString('{"type":["string","null"],"pattern"', self::schemaOf('text', '"min_length": 7', true, $mask));
        self::assertStringContainsString('{"type":["string","null"],"pattern"', self::schemaOf('text', '"min_length": 8', false, $mask));
    }

    public function testAnEntryLeavesOutWhatHasNoValue(): void
    {
        // GIVEN
        $field = static fn(string $name, string $kind, string $more = ''): string => \sprintf('{"name": "%s", "kind": "%s", "classification": "public", "description": "Inside."%s}', $name, $kind, $more);
        $about = \sprintf('"of": {"kind": "structure", "fields": [%s]}', implode(', ', [$field('level', 'integer', ', "required": true'), $field('note', 'text', ', "max_length": 9'), $field('born_on', 'date'), $field('sum', 'integer'), $field('mail', 'text')]));

        // WHEN
        $schema = self::schemaOf('list', $about, false, static function (Field $list): Field {
            self::assertInstanceOf(ListField::class, $list);

            return $list->showing(new Fields(...array_map(static fn(Field $inside): Field => \in_array($inside->name->value, ['born_on', 'sum', 'mail'], true) ? new MaskedField($inside) : $inside, iterator_to_array($list->fields()))));
        });

        // THEN
        self::assertJsonStringEqualsJsonString(<<<'JSON'
            {"type": "array", "maxItems": 1000, "description": "A field.", "items": {"type": "object", "properties": {
                "level": {"type": "integer", "description": "Inside."},
                "note": {"type": "string", "maxLength": 9, "description": "Inside."},
                "born_on": {"type": "string", "pattern": "^[0-9]{4}$", "description": "Inside."},
                "sum": {"type": "null", "description": "Inside."},
                "mail": {"type": ["string", "null"], "pattern": "^…[\\s\\S]{4}$", "description": "Inside."}
            }, "required": ["level"]}}
            JSON, $schema);
    }

    /** @param \Closure(Field): Field|null $seen what somebody sees of the field */
    private static function schemaOf(string $kind, string $about, bool $required, ?\Closure $seen = null): string
    {
        $definition = new TypeDefinitionParser()->parse(\sprintf(
            '{"name": "paper", "description": "A paper.", "fields": [{"name": "one", "kind": "%s", "classification": "public", "description": "A field.", "required": %s%s}]}',
            $kind,
            $required ? 'true' : 'false',
            $about === '' ? '' : ', ' . $about,
        ));
        $fields = array_map($seen ?? static fn(Field $field): Field => $field, iterator_to_array($definition->fields));
        $type = Type::define(new TypeId('0195c1a2-7b3e-7f10-9c44-000000000001'), $definition->showing(new Fields(...$fields)), new \DateTimeImmutable('2026-12-28 12:00:00'));
        /** @var array{'$schema': string, title: string, description: string, type: string, properties: array<string, mixed>, required: list<string>} $schema */
        $schema = json_decode($written = VisibleSchema::write(VisibleType::everything($type)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('{"$schema":"https://json-schema.org/draft/2020-12/schema","title":"paper","description":"A paper.","type":"object","properties":{"one":', $written);
        self::assertSame(['one'], $schema['required']);

        return json_encode($schema['properties']['one'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }
}
