<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Access\Document\AccessDocuments;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Description;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\TypeName;
use App\Domain\Types\Value\MaskedValue;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;

final class ObjectContentParserTest extends ObjectsTestCase
{
    public function testAFieldOfEveryKindIsRead(): void
    {
        // WHEN
        $content = self::content(<<<'JSON'
            {"reference": "/objects/order/0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11", "external_address": "https://example.com/1", "choice": "a", "boolean": false, "datetime": "2026-12-31T12:00:00+02:00",
             "date": "2026-12-31", "decimal": 1.5, "integer": 9223372036854775807, "text": "żółć"}
            JSON);

        // THEN
        $read = [];

        foreach (self::fields() as $field) {
            $read[$field->name->value] = $content->valueOf($field->name)?->toJson();
        }

        self::assertSame([
            'text' => 'żółć',
            'integer' => \PHP_INT_MAX,
            'decimal' => 1.5,
            'date' => '2026-12-31',
            'datetime' => '2026-12-31T10:00:00Z',
            'boolean' => false,
            'choice' => 'a',
            'external_address' => 'https://example.com/1',
            'reference' => '0195c1a2-7b3e-7f10-9c44-2a6d5e8f0b11',
        ], $read);
    }

    public function testAFieldWithoutAValueHasNone(): void
    {
        // WHEN
        $content = self::content('{"integer": 0, "text": null}');

        // THEN
        self::assertNull($content->valueOf(new FieldName('text')));
        self::assertNull($content->valueOf(new FieldName('date')));
        self::assertSame(0, $content->valueOf(new FieldName('integer'))?->toJson());
    }

    /** @param list<string> $expected each a pointer and a code */
    #[DataProvider('refused')]
    public function testEverythingWrongIsFoundAtOnce(array $expected, string $json): void
    {
        try {
            // WHEN
            self::content($json);
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            $findings = [];

            foreach ($refusal->findings as $finding) {
                $findings[] = $finding->pointer . ' ' . $finding->code;
            }

            self::assertSame($expected, $findings);
            self::assertSame(\sprintf('The object is not valid: %d finding(s).', \count($expected)), $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        yield 'not JSON' => [[' source.malformed_json'], '{'];
        yield 'not an object' => [[' mapping.type'], '[]'];
        yield 'a missing value' => [['/integer object.required'], '{}'];
        yield 'an empty value' => [['/integer object.required'], '{"integer": null}'];
        yield 'values of another type' => [
            ['/text mapping.type', '/integer mapping.type', '/decimal mapping.type', '/date mapping.type', '/datetime mapping.type', '/boolean mapping.type', '/choice mapping.type', '/external_address mapping.type'],
            '{"text": 1, "integer": 1.5, "decimal": "1.5", "date": 1, "datetime": 1, "boolean": 0, "choice": 1, "external_address": {}}',
        ];
        yield 'values a field does not allow, next to others' => [
            ['/text object.value_not_valid', '/integer object.required', '/decimal mapping.type', '/choice object.value_not_valid', '/a~1b object.unknown_field', '/unknown object.unknown_field'],
            '{"a/b": 1, "unknown": null, "text": "12345678901", "decimal": "x", "choice": "c"}',
        ];
        $members = array_map(static fn(int $number): string => 'm' . $number, range(1, 1000));
        $unknown = json_encode(array_fill_keys($members, 1), \JSON_THROW_ON_ERROR);
        $refused = static fn(int $count): array => array_map(static fn(string $member): string => \sprintf('/%s object.unknown_field', $member), \array_slice($members, 0, $count));
        yield 'as many findings as are reported' => [['/integer object.required', ...$refused(999)], $unknown];
        yield 'one more' => [$refused(1000), substr($unknown, 0, -1) . ',"integer":1, "more": 1}'];
        // The document, two members and the entries, of which all but one follow a comma.
        $nested = static fn(int $values, string $of = '1'): string => '{"integer": 1, "text": [' . substr(str_repeat($of . ',', $values), 0, -1) . ']}';
        yield 'as many values as allowed' => [['/text mapping.type'], $nested(49_998)];
        yield 'one value more' => [[' object.too_many_values'], $nested(49_999)];
        yield 'as many lists as allowed' => [['/text mapping.type'], $nested(24_999, '[]')];
        yield 'one list more' => [[' object.too_many_values'], $nested(25_000, '[]')];
        yield 'too many objects' => [[' object.too_many_values'], $nested(25_000, '{}')];
        yield 'too many after a text that ends with a backslash' => [[' object.too_many_values'], str_replace('{"integer": 1', '{"choice": "\\\\"', $nested(49_999))];
        yield 'a text full of brackets that does not end' => [[' source.malformed_json'], '{"text": "' . str_repeat('[', 50_001)];
        yield 'a text full of brackets' => [['/text object.value_not_valid'], json_encode(['integer' => 1, 'text' => str_repeat('{["\\', 500_000)], \JSON_THROW_ON_ERROR)];
        yield 'a large document that is not JSON' => [[' source.malformed_json'], str_repeat('a', 512 * 1024 + 1)];
        yield 'an integer beyond 64 bits' => [['/integer mapping.type'], '{"integer": 9223372036854775808}'];
        yield 'a text no option can be' => [['/choice object.value_not_valid'], '{"integer": 1, "choice": ""}'];
    }

    /** @param list<string> $expected each a pointer and a code */
    #[DataProvider('refusedStructures')]
    public function testWhatIsWrongInAStructureIsAtItsPlace(array $expected, string $json): void
    {
        try {
            // WHEN
            ObjectContentParser::parse(self::withStructures(), $json);
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_map(static fn(MappingError $finding): string => $finding->pointer . ' ' . $finding->code, $refusal->findings->errors));
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedStructures(): iterable
    {
        yield 'a missing one' => [['/address object.required'], '{}'];
        yield 'null' => [['/address object.required'], '{"address": null}'];
        yield 'one without fields' => [['/address object.required'], '{"address": {}}'];
        yield 'one of nulls' => [['/address object.required'], '{"address": {"city": null, "floor": null}}'];
        yield 'no object' => [['/address mapping.type', '/contact mapping.type'], '{"address": "Lublin", "contact": ["a"]}'];
        yield 'a missing field of it' => [['/address/city object.required'], '{"address": {"floor": 1}}'];
        yield 'a missing field of an optional one' => [['/contact/phone object.required'], '{"address": {"city": "a"}, "contact": {"mail": "a"}}'];
        yield 'everything at once' => [
            ['/address/city object.value_not_valid', '/address/floor mapping.type', '/address/nope object.unknown_field', '/contact/nope object.unknown_field', '/other object.unknown_field'],
            '{"address": {"city": "far too long", "floor": "1", "nope": 1}, "contact": {"nope": null}, "other": 1}',
        ];
    }

    public function testAStructureWithoutAnyValueIsNone(): void
    {
        // GIVEN
        $read = static fn(string $json): ObjectContent => ObjectContentParser::parse(self::withStructures(), $json);
        $without = $read('{"address": {"city": "a"}}');

        // THEN
        foreach (['null', '{}', '{"phone": null}', '{"phone": null, "mail": null}'] as $contact) {
            self::assertTrue($read('{"address": {"floor": null, "city": "a"}, "contact": ' . $contact . '}')->equals($without), $contact);
        }

        self::assertNull($without->valueOf(new FieldName('contact')));
        self::assertSame('{"address":{"city":"a"}}', $without->toJson());
    }

    public function testAStructureMayHoldALongText(): void
    {
        // GIVEN
        $mail = str_repeat('a', 900_000);

        // WHEN
        $content = ObjectContentParser::parse(self::withStructures(), \sprintf('{"address": {"city": "a"}, "contact": {"phone": "1", "mail": "%s"}}', $mail));

        // THEN
        self::assertEquals((object) ['phone' => '1', 'mail' => $mail], $content->valueOf(new FieldName('contact'))?->toJson());
    }

    public function testAChangeInAStructureIsAChangeOfTheStructure(): void
    {
        // GIVEN
        $read = static fn(string $json): ObjectContent => ObjectContentParser::parse(self::withStructures(), $json);
        $before = $read('{"address": {"city": "a", "floor": 1}, "contact": {"phone": "1"}}');

        foreach ([
            '{"contact": {"phone": "1"}, "address": {"floor": 1, "city": "a"}}' => [],
            '{"address": {"city": "a", "floor": 2}, "contact": {"phone": "1"}}' => ['address'],
            '{"address": {"city": "a"}, "contact": {"phone": "1", "mail": "a"}}' => ['address', 'contact'],
            '{"address": {"city": "a", "floor": 1}}' => ['contact'],
        ] as $json => $changed) {
            // THEN
            self::assertSame($changed, array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($read($json)->fieldsChangedSince($before), false)), $json);
            self::assertSame($changed === [], $read($json)->equals($before), $json);
        }
    }

    /** @param list<string> $expected each a pointer and a code */
    #[DataProvider('refusedLists')]
    public function testWhatIsWrongInAListIsAtItsPlace(array $expected, string $json): void
    {
        try {
            // WHEN
            ObjectContentParser::parse(self::withLists(), $json);
            self::fail('The object was accepted.');
        } catch (ObjectNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_map(static fn(MappingError $finding): string => $finding->pointer . ' ' . $finding->code, $refusal->findings->errors));
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedLists(): iterable
    {
        yield 'a missing one' => [['/items object.required'], '{}'];
        yield 'an empty one' => [['/items object.required'], '{"items": []}'];
        yield 'no list' => [['/items mapping.type', '/tags mapping.type'], '{"items": {"quantity": 1}, "tags": "a"}'];
        yield 'too long' => [['/items object.value_not_valid', '/tags object.value_not_valid'], '{"items": [1, 1, 1, 1], "tags": ["a", "b", "c"]}'];
        yield 'entries without a value' => [
            ['/items/0 object.empty_entry', '/items/1 object.empty_entry', '/items/2 object.empty_entry', '/tags/1 object.empty_entry'],
            '{"items": [null, {}, {"name": null}], "tags": ["a", null]}',
        ];
        yield 'everything at once' => [
            ['/items/0/quantity object.required', '/items/1 mapping.type', '/items/2/quantity mapping.type', '/items/2/nope object.unknown_field', '/tags/0 mapping.type', '/tags/1 object.value_not_valid'],
            '{"items": [{"name": "a"}, 1, {"quantity": "1", "nope": 1}], "tags": [1, "far too long"]}',
        ];
    }

    public function testAListKeepsItsOrder(): void
    {
        // GIVEN
        $read = static fn(string $json): ObjectContent => ObjectContentParser::parse(self::withLists(), $json);
        $before = $read('{"tags": ["b", "a"], "items": [{"quantity": 2, "name": null}, {"name": "x", "quantity": 1}]}');

        foreach ([
            '{"items": [{"quantity": 2}, {"quantity": 1, "name": "x"}], "tags": ["b", "a"]}' => [],
            '{"items": [{"quantity": 1, "name": "x"}, {"quantity": 2}], "tags": ["b", "a"]}' => ['items'],
            '{"items": [{"quantity": 2}, {"quantity": 1, "name": "y"}], "tags": ["b"]}' => ['items', 'tags'],
            '{"items": [{"quantity": 2}, {"quantity": 1, "name": "x"}], "tags": []}' => ['tags'],
        ] as $json => $changed) {
            // THEN
            self::assertSame($changed, array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($read($json)->fieldsChangedSince($before), false)), $json);
        }

        self::assertSame('{"items":[{"quantity":2},{"quantity":1,"name":"x"}],"tags":["b","a"]}', $before->toJson());
        self::assertTrue($read($before->toJson())->equals($before));
    }

    public function testAnEmptyListIsNone(): void
    {
        // GIVEN
        $read = static fn(string $tags): ObjectContent => ObjectContentParser::parse(self::withLists(), \sprintf('{"items": [{"quantity": 1}], "tags": %s}', $tags));

        // THEN
        self::assertTrue($read('[]')->equals($read('null')));
        self::assertNull($read('[]')->valueOf(new FieldName('tags')));
    }

    public function testAFieldOfAnUnknownClassIsAMistakeInTheStore(): void
    {
        // GIVEN
        $field = new class (new FieldName('a'), new Classification('public'), new Description('A field.'), false) extends Field {};

        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        ObjectContentParser::parse(new Fields($field), '{"a": 1}');
    }

    /** @param array<string, string> $rules */
    #[DataProvider('shown')]
    public function testWhatIsReadOfAStoredContentIsWhatIsShown(Fields $fields, array $rules, string $stored, string $expected): void
    {
        // GIVEN
        $rule = json_encode(['classifications' => ['public' => 'show'], 'fields' => (object) $rules], \JSON_THROW_ON_ERROR);
        $shown = new AccessDocuments()->profile(\sprintf('{"description": "A.", "types": {"order": %s}}', $rule))->named(new ProfileName('reader'))->types->of(new TypeName('order'))?->shown($fields);
        self::assertNotNull($shown);

        // WHEN
        $content = ObjectContentParser::shown($shown, $stored);

        // THEN
        self::assertJsonStringEqualsJsonString($expected, $content->toJson());
        self::assertStringNotContainsString('secret', serialize($content));
    }

    /** @return iterable<string, array{Fields, array<string, string>, string, string}> */
    public static function shown(): iterable
    {
        yield 'everything' => [self::withLists(), [], '{"items": [{"quantity": 1}], "tags": ["a"]}', '{"items": [{"quantity": 1}], "tags": ["a"]}'];
        yield 'a hidden field' => [self::fields(), ['text' => 'hide'], '{"integer": 1, "text": "secret"}', '{"integer": 1}'];
        yield 'a masked text' => [self::fields(), ['text' => 'mask'], '{"integer": 1, "text": "secret1234"}', '{"integer": 1, "text": "…1234"}'];
        yield 'a field that is required is hidden' => [self::withStructures(), ['address.city' => 'hide'], '{"address": {"city": "secret", "floor": 1}, "contact": {"phone": "1"}}', '{"address": {"floor": 1}, "contact": {"phone": "1"}}'];
        yield 'nothing is left of a structure' => [self::withStructures(), ['address.city' => 'hide', 'contact.phone' => 'hide'], '{"address": {"city": "secret"}, "contact": {"phone": "secret", "mail": "b"}}', '{"contact": {"mail": "b"}}'];
        yield 'nothing is left of an entry' => [self::withLists(), ['items.quantity' => 'hide'], '{"items": [{"quantity": 1}, {"quantity": 2, "name": "a"}], "tags": ["a"]}', '{"items": [{"name": "a"}], "tags": ["a"]}'];
        yield 'nothing is left of a list' => [self::withLists(), ['items.quantity' => 'hide'], '{"items": [{"quantity": 1}], "tags": ["a"]}', '{"tags": ["a"]}'];
        yield 'a masked entry' => [self::withLists(), ['items.name' => 'mask'], '{"items": [{"quantity": 1, "name": "secret1234"}, {"quantity": 2}]}', '{"items": [{"quantity": 1, "name": "…1234"}, {"quantity": 2}]}'];
    }

    public function testAMaskedStructureOrListIsThereOnlyWithSomethingInside(): void
    {
        // GIVEN
        $mask = static fn(Fields $fields): Fields => new Fields(...array_map(static fn(Field $field): Field => $field instanceof StructureField || $field instanceof ListField ? new MaskedField($field) : $field, iterator_to_array($fields)));
        $structures = ObjectContentParser::shown($mask(self::withStructures()), '{"address": {"city": "a"}, "contact": {}}');
        $lists = ObjectContentParser::shown($mask(self::withLists()), '{"items": [{"quantity": 1}, {"quantity": 2}], "tags": []}');
        $masked = new MaskedValue(null);

        // THEN
        self::assertEquals($masked, $structures->valueOf(new FieldName('address')));
        self::assertNull($structures->valueOf(new FieldName('contact')));
        self::assertEquals($masked, $lists->valueOf(new FieldName('items')));
        self::assertNull($lists->valueOf(new FieldName('tags')));
    }

    public function testAStoredValueThatIsNoneIsRefused(): void
    {
        // THEN
        $this->expectException(ObjectNotValid::class);

        // WHEN
        ObjectContentParser::shown(self::fields(), '{"integer": "a"}');
    }

    private static function withStructures(): Fields
    {
        $field = static fn(string $name, string $kind, array $members = []): array => ['name' => $name, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'] + $members;

        return new TypeDefinitionParser()->parse(json_encode(['name' => 'customer', 'description' => 'A customer.', 'fields' => [
            $field('address', 'structure', ['required' => true, 'fields' => [$field('city', 'text', ['required' => true, 'max_length' => 5]), $field('floor', 'integer')]]),
            $field('contact', 'structure', ['fields' => [$field('phone', 'text', ['required' => true]), $field('mail', 'text')]]),
        ]], \JSON_THROW_ON_ERROR))->fields;
    }

    private static function withLists(): Fields
    {
        return new TypeDefinitionParser()->parse(<<<'JSON'
            {"name": "order", "description": "An order.", "fields": [
                {"name": "items", "kind": "list", "max_items": 3, "required": true, "classification": "public", "description": "Its items.", "of": {"kind": "structure", "fields": [
                    {"name": "quantity", "kind": "integer", "required": true, "classification": "public", "description": "How many."},
                    {"name": "name", "kind": "text", "classification": "public", "description": "Of what."}
                ]}},
                {"name": "tags", "kind": "list", "max_items": 2, "classification": "public", "description": "Its tags.", "of": {"kind": "text", "max_length": 5}}
            ]}
            JSON)->fields;
    }
}
