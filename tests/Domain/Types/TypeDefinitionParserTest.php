<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Field\Field;
use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\Attributes\DataProvider;

final class TypeDefinitionParserTest extends DefinitionTestCase
{
    public function testItReadsADefinition(): void
    {
        // WHEN
        $definition = self::parse([self::field(['name' => 'email', 'classification' => 'pii', 'description' => 'Where to write.']), self::field(['name' => 'age', 'kind' => 'integer'])]);

        // THEN
        self::assertSame('customer', $definition->name->value);
        self::assertSame('A customer.', $definition->description->value);
        self::assertSame(['email', 'age'], array_map(static fn(Field $field): string => $field->name->value, iterator_to_array($definition->fields)));
        self::assertSame('pii', self::firstOf($definition->fields)->classification->value);
        self::assertSame('Where to write.', self::firstOf($definition->fields)->description->value);
    }

    public function testItReportsEveryFindingAtItsOwnPointer(): void
    {
        // GIVEN
        $json = <<<'JSON'
            {
                "name": "Order",
                "audited": true,
                "fields": [
                    {"kind": "decimal", "name": "2x", "precision": 99, "extra": 1},
                    {"kind": "reference", "name": "customer", "target": "customer"},
                    {"kind": "choice", "name": "status", "classification": "public", "description": " "},
                    {"name": "a", "classification": "public", "description": "No kind."},
                    {"kind": 5, "name": "b", "classification": "public", "description": "Not a kind."},
                    7
                ]
            }
            JSON;

        // WHEN
        $refusal = self::assertRefused([
            '/name schema.pattern',
            '/description schema.required',
            '/audited schema.additionalProperties',
            '/fields/0/name schema.pattern',
            '/fields/0/precision schema.maximum',
            '/fields/0/scale schema.required',
            '/fields/0/classification schema.required',
            '/fields/0/description schema.required',
            '/fields/0/extra schema.additionalProperties',
            '/fields/1/kind definition.unknown_kind',
            '/fields/1/classification schema.required',
            '/fields/1/description schema.required',
            '/fields/2/description schema.pattern',
            '/fields/2/options schema.required',
            '/fields/3/kind definition.unknown_kind',
            '/fields/4/kind definition.unknown_kind',
            '/fields/5 schema.type',
        ], $json);

        // THEN
        self::assertSame('The type definition is not valid: 17 finding(s).', $refusal->getMessage());
    }

    public function testAFindingCarriesAMessageAndTheInput(): void
    {
        // WHEN
        $refusal = self::assertRefused(['/fields/0/kind definition.unknown_kind'], self::document(['fields' => [self::field(['kind' => 'list'])]]));

        // THEN
        self::assertSame('The kind of a field is one of: text, integer, decimal, date, datetime, boolean, choice, external_address.', $refusal->findings->errors[0]->message);
        self::assertSame('list', $refusal->findings->errors[0]->input);
    }

    /** @param list<string> $expected */
    #[DataProvider('refused')]
    public function testItRefusesADocumentThatIsNotADefinition(string $json, array $expected): void
    {
        // WHEN / THEN
        self::assertRefused($expected, $json);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refused(): iterable
    {
        yield 'not JSON' => ['{', [' source.malformed_json']];
        yield 'a number beyond any float' => ['{"name": 1e999}', [' source.malformed_json']];
        yield 'not an object' => ['[]', [' schema.type']];
        yield 'nothing' => ['{}', ['/name schema.required', '/description schema.required', '/fields schema.required']];
        yield 'fields that are not a list' => [self::document(['fields' => 'a']), ['/fields schema.type']];
        yield 'fields that are an object' => [self::document(['fields' => ['a' => 1]]), ['/fields schema.type']];
        yield 'no fields' => [self::document(['fields' => []]), ['/fields schema.minItems']];
        yield 'too many fields, of which only the allowed ones are judged' => [self::document(['fields' => [...self::fields(100), 7]]), ['/fields schema.maxItems']];
        yield 'members of the wrong type' => [
            self::document(['name' => 1, 'description' => 2, 'fields' => [self::field(['name' => 3, 'required' => 'yes'])]]),
            ['/name schema.type', '/description schema.type', '/fields/0/name schema.type', '/fields/0/required schema.type'],
        ];
        yield 'names too long' => [
            self::document(['name' => str_repeat('a', 25), 'fields' => [self::field(['name' => str_repeat('a', 25), 'classification' => str_repeat('a', 25)])]]),
            ['/name schema.maxLength', '/fields/0/name schema.maxLength', '/fields/0/classification schema.maxLength'],
        ];
        yield 'descriptions too long' => [
            self::document(['description' => str_repeat('ż', 1001), 'fields' => [self::field(['description' => str_repeat('ż', 1001)])]]),
            ['/description schema.maxLength', '/fields/0/description schema.maxLength'],
        ];
        yield 'a description PostgreSQL cannot store' => [self::document(['description' => "a\0b"]), ['/description schema.pattern']];
        yield 'an integer written as a decimal' => [
            str_replace('"kind":"text"', '"kind":"text","max_length":1.0', self::document([])),
            ['/fields/0/max_length mapping.type'],
        ];
        yield 'an integer written as a decimal beside a broken rule' => [
            str_replace('"kind":"text"', '"kind":"text","filterable":true,"max_length":256.0', self::document(['name' => 'a_v1'])),
            ['/fields/0/max_length mapping.type'],
        ];
    }

    public function testItAcceptsADefinitionAtItsLimits(): void
    {
        // GIVEN
        $json = self::document(['name' => str_repeat('a', 24), 'description' => str_repeat('ż', 999) . "\n", 'fields' => self::fields(100)]);

        // WHEN
        $definition = new TypeDefinitionParser()->parse($json);

        // THEN
        self::assertCount(100, $definition->fields);
    }

    /** @return list<\stdClass> */
    private static function fields(int $count): array
    {
        return array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number]), range(1, $count));
    }

    public function testWhatItWritesItReadsBackAsTheSameDefinition(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();
        $definition = self::parse([
            self::field(['name' => 'a', 'max_length' => 10, 'required' => true, 'filterable' => true]),
            self::field(['name' => 'b', 'kind' => 'integer']),
            self::field(['name' => 'c', 'kind' => 'decimal', 'precision' => 5, 'scale' => 0]),
            self::field(['name' => 'd', 'kind' => 'date']),
            self::field(['name' => 'e', 'kind' => 'datetime']),
            self::field(['name' => 'f', 'kind' => 'boolean']),
            self::field(['name' => 'g', 'kind' => 'choice', 'options' => ['01', '1']]),
            self::field(['name' => 'h', 'kind' => 'external_address']),
            self::field(['name' => 'i', 'min_length' => 1]),
            self::field(['name' => 'j', 'kind' => 'integer', 'min' => 0, 'max' => \PHP_INT_MAX]),
            self::field(['name' => 'k', 'kind' => 'decimal', 'precision' => 15, 'scale' => 2, 'min' => 0, 'max' => 9999999999999.99]),
            self::field(['name' => 'l', 'kind' => 'date', 'min' => '2020-01-01', 'max' => '2026-12-31']),
            self::field(['name' => 'm', 'kind' => 'datetime', 'min' => '2020-01-01T00:00:00+02:00']),
        ]);

        // WHEN
        $read = $parser->parse($parser->write($definition));

        // THEN
        self::assertTrue($read->equals($definition));
    }

    public function testTheSameLimitsWrittenDifferentlyAreTheSameDefinition(): void
    {
        // GIVEN
        $definition = static fn(string $decimal, string $moment): string => \sprintf(
            '{"name": "a", "description": "A.", "fields": [
                {"name": "b", "kind": "decimal", "precision": 5, "scale": 2, "min": %s, "classification": "public", "description": "B."},
                {"name": "c", "kind": "datetime", "min": "%s", "classification": "public", "description": "C."}
            ]}',
            $decimal,
            $moment,
        );
        $parser = new TypeDefinitionParser();

        // WHEN
        $one = $parser->parse($definition('-0.0', '2026-01-01T01:00:00+01:00'));
        $other = $parser->parse($definition('0', '2026-01-01T00:00:00Z'));

        // THEN
        self::assertTrue($one->equals($other));
        self::assertSame($parser->write($one), $parser->write($other));
    }

    public function testItWritesTextAsItIsAndLeavesDefaultsOut(): void
    {
        // GIVEN
        $definition = self::parse([self::field(['required' => false, 'max_length' => 1_000_000, 'description' => 'a/ż'])]);

        // WHEN
        $json = new TypeDefinitionParser()->write($definition);

        // THEN
        self::assertSame('{"name":"customer","description":"A customer.","fields":[{"kind":"text","name":"status","classification":"public","description":"a/ż"}]}', $json);
    }
}
