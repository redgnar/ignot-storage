<?php

declare(strict_types=1);

namespace App\Tests\Domain\Objects;

use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Types\Field\FieldName;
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
            $read[$field->name->value] = $content->valueOf($field->name)?->value;
        }

        self::assertSame([
            'text' => 'żółć',
            'integer' => \PHP_INT_MAX,
            'decimal' => '1.50',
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
        self::assertSame(0, $content->valueOf(new FieldName('integer'))?->value);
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
        $nested = '{"integer": 1, "text": []}';
        yield 'a nested value in a document of half a megabyte' => [['/text mapping.type'], str_pad($nested, 512 * 1024)];
        yield 'a nested value in a larger one' => [[' object.nested_value'], str_pad($nested, 512 * 1024 + 1)];
        yield 'a large document of flat values' => [['/text object.value_not_valid'], \sprintf('{"integer": 1, "text": "%s"}', str_repeat('a', 512 * 1024))];
        yield 'a large document that is not JSON' => [[' source.malformed_json'], str_repeat('a', 512 * 1024 + 1)];
        yield 'an integer beyond 64 bits' => [['/integer mapping.type'], '{"integer": 9223372036854775808}'];
        yield 'a text no option can be' => [['/choice object.value_not_valid'], '{"integer": 1, "choice": ""}'];
    }
}
