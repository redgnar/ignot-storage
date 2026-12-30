<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Types\Description;
use App\Domain\Types\Field\Classification;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\TypeDefinitionParser;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;

final class ObjectContentParserTest extends ObjectsTestCase
{
    public function testAFieldOfEveryKindIsRead(): void
    {
        // WHEN
        $content = self::content(<<<'JSON'
            {"external_address": "https://example.com/1", "choice": "a", "boolean": false, "datetime": "2026-12-31T12:00:00+02:00",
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
        yield 'as many members as are looked at' => [
            ['/integer object.required', ...array_map(static fn(string $member): string => \sprintf('/%s object.unknown_field', $member), $members)],
            $unknown,
        ];
        yield 'one member more' => [[' object.too_many_members'], substr($unknown, 0, -1) . ',"integer":1}'];
        $nested = static fn(int $lists): string => '{"integer": 1, "text": [' . substr(str_repeat('[],', $lists), 0, -1) . ']}';
        yield 'as many objects and lists as allowed' => [['/text mapping.type'], $nested(19_998)];
        yield 'one more' => [[' object.too_many_nested'], $nested(19_999)];
        yield 'more objects' => [[' object.too_many_nested'], str_replace('[]', '{}', $nested(19_999))];
        yield 'too many after a text that ends with a backslash' => [[' object.too_many_nested'], str_replace('{"integer": 1', '{"choice": "\\\\"', $nested(19_999))];
        yield 'a text full of brackets that does not end' => [[' source.malformed_json'], '{"text": "' . str_repeat('[', 20_001)];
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

    public function testAStructureHasNoMoreMembersThanAnObject(): void
    {
        // GIVEN
        $members = static fn(int $count): string => json_encode(['address' => array_fill_keys(array_map(static fn(int $number): string => 'n' . $number, range(1, $count)), 1)], \JSON_THROW_ON_ERROR);
        $findings = static function (string $json): array {
            try {
                ObjectContentParser::parse(self::withStructures(), $json);
                self::fail('The object was accepted.');
            } catch (ObjectNotValid $refusal) {
                return $refusal->findings->errors;
            }
        };

        // THEN
        self::assertCount(1001, $findings($members(1000)));
        self::assertSame(['/address object.too_many_members'], array_map(static fn(MappingError $finding): string => $finding->pointer . ' ' . $finding->code, $findings($members(1001))));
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

    private static function withStructures(): Fields
    {
        $field = static fn(string $name, string $kind, array $members = []): array => ['name' => $name, 'kind' => $kind, 'classification' => 'public', 'description' => 'A field.'] + $members;

        return new TypeDefinitionParser()->parse(json_encode(['name' => 'customer', 'description' => 'A customer.', 'fields' => [
            $field('address', 'structure', ['required' => true, 'fields' => [$field('city', 'text', ['required' => true, 'max_length' => 5]), $field('floor', 'integer')]]),
            $field('contact', 'structure', ['fields' => [$field('phone', 'text', ['required' => true]), $field('mail', 'text')]]),
        ]], \JSON_THROW_ON_ERROR))->fields;
    }
}
