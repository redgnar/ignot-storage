<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\ComparedFields;
use App\Domain\Types\Exception\DefinitionNotValid;
use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookup;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use Ingot\Error\MappingError;
use PHPUnit\Framework\Attributes\DataProvider;

final class LookupsTest extends DefinitionTestCase
{
    public function testADefinitionKeepsItsLookups(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();
        $json = self::withLookups([['equal' => ['a', 'b'], 'sort' => 'c'], ['equal' => ['c', 'b']]]);

        // WHEN
        $definition = $parser->parse($json);

        // THEN
        self::assertSame([['a', 'b', 'c'], ['c', 'b']], self::names($definition));
        self::assertCount(2, $definition->lookups);
        self::assertStringContainsString('"lookups":[{"equal":["a","b"],"sort":"c"},{"equal":["c","b"]}]', $parser->write($definition));
        self::assertTrue($parser->parse($parser->write($definition))->equals($definition));
    }

    public function testATypeGetsOtherLookups(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();
        $definition = $parser->parse(self::withLookups([['equal' => ['a', 'b']]]));

        // WHEN
        $lookups = $parser->parseLookups($definition, '{"lookups": [{"equal": ["c", "b"], "sort": "a"}]}');

        // THEN
        self::assertSame([['c', 'b', 'a']], self::names($definition->withLookups($lookups)));
        self::assertTrue($definition->withLookups($lookups)->withLookups($definition->lookups)->equals($definition));
    }

    /** @param list<string> $expected */
    #[DataProvider('refusedForAType')]
    public function testOnlyLookupsTheTypeCanHaveAreTaken(string $json, array $expected): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();
        $definition = $parser->parse(self::withLookups([]));

        try {
            // WHEN
            $parser->parseLookups($definition, $json);
            self::fail('It was accepted.');
        } catch (DefinitionNotValid $refusal) {
            // THEN
            self::assertSame($expected, array_map(static fn(MappingError $finding): string => $finding->pointer . ' ' . $finding->code, $refusal->findings->errors));
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusedForAType(): iterable
    {
        yield 'no JSON' => ['{', [' source.malformed_json']];
        yield 'none' => ['{}', ['/lookups schema.required']];
        yield 'more than lookups' => ['{"lookups": [], "name": "other"}', ['/name schema.additionalProperties']];
        yield 'a field that is not there' => ['{"lookups": [{"equal": ["a", "x"]}]}', ['/lookups/0/equal/1 definition.no_lookup_field']];
    }

    public function testADefinitionNeedsNoLookups(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();

        // WHEN
        $definition = $parser->parse(self::document([]));

        // THEN
        self::assertTrue($definition->equals($parser->parse(self::withLookups([], [self::field([])]))));
        self::assertStringNotContainsString('lookups', $parser->write($definition));
    }

    /**
     * @param list<mixed> $lookups
     * @param list<string> $expected
     */
    #[DataProvider('refused')]
    public function testItSaysWhatIsWrongWithALookup(array $lookups, array $expected, ?string $message = null): void
    {
        // WHEN
        $refusal = self::assertRefused($expected, self::withLookups($lookups));

        // THEN
        self::assertSame($message ?? $refusal->findings->errors[0]->message, $refusal->findings->errors[0]->message);
    }

    /** @return iterable<string, array{0: list<mixed>, 1: list<string>, 2?: string}> */
    public static function refused(): iterable
    {
        yield 'an unknown field' => [[['equal' => ['a', 'x'], 'sort' => 'y']], ['/lookups/0/equal/1 definition.no_lookup_field', '/lookups/0/sort definition.no_lookup_field'], 'The type itself has no filterable field "x".'];
        yield 'a field that is not filterable' => [[['equal' => ['a', 'plain']]], ['/lookups/0/equal/1 definition.no_lookup_field']];
        yield 'a structure and a field in it' => [[['equal' => ['a', 'place']], ['equal' => ['a', 'city']]], ['/lookups/0/equal/1 definition.no_lookup_field', '/lookups/1/equal/1 definition.no_lookup_field']];
        yield 'a field twice' => [[['equal' => ['a', 'b', 'a'], 'sort' => 'b']], ['/lookups/0/equal/2 definition.duplicate_lookup_field', '/lookups/0/sort definition.duplicate_lookup_field'], 'The lookup has the field "a" already.'];
        yield 'one field' => [[['equal' => ['a']]], ['/lookups/0 definition.needless_lookup'], 'A lookup needs two fields: one alone is fast already.'];
        yield 'the same twice' => [[['equal' => ['a', 'b']], ['equal' => ['b', 'a']], ['equal' => ['a'], 'sort' => 'b']], ['/lookups/2 definition.duplicate_lookup'], 'It has the same fields in the same order as lookup 0.'];
        yield 'too much text' => [[['equal' => ['long', 'longer', 'last'], 'sort' => 'ref']], ['/lookups/0 definition.too_much_lookup_text'], 'The fields of a lookup can have 650 characters together, counted as for "filterable"; these have 651.'];
        yield 'too many fields' => [[['equal' => ['a', 'b', 'c', 'long']]], ['/lookups/0/equal schema.maxItems']];
        yield 'no field' => [[['equal' => [], 'sort' => 'a']], ['/lookups/0/equal schema.minItems']];
        yield 'too many' => [array_fill(0, 9, ['equal' => ['a', 'b']]), ['/lookups schema.maxItems']];
    }

    public function testAsMuchTextAsAllowedIsAccepted(): void
    {
        // WHEN
        $definition = new TypeDefinitionParser()->parse(self::withLookups([['equal' => ['long', 'longer', 'exact'], 'sort' => 'a'], ['equal' => ['long', 'longer', 'kind'], 'sort' => 'ref']]));

        // THEN
        self::assertCount(2, $definition->lookups);
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('impossible')]
    public function testWhatCannotBeALookupCannotBeBuilt(\Closure $build, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        $build();
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function impossible(): iterable
    {
        yield 'nothing compared' => [static fn() => new ComparedFields(), 'A lookup compares 1 to 3 fields.'];
        yield 'four compared' => [static fn() => self::lookup(['a', 'b', 'c', 'd']), 'A lookup compares 1 to 3 fields.'];
        yield 'one field' => [static fn() => self::lookup(['a']), 'A lookup needs two fields: one alone is fast already.'];
        yield 'a field twice' => [static fn() => self::lookup(['a'], 'a'), 'A lookup has a field once.'];
        yield 'nine' => [static fn() => new Lookups(...array_map(static fn(int $number): Lookup => self::lookup(['a', 'b' . $number]), range(1, 9))), 'A type has at most 8 lookups.'];
        yield 'the same twice' => [static fn() => new Lookups(self::lookup(['a', 'b']), self::lookup(['a', 'c']), self::lookup(['a'], 'b')), 'Two lookups have the same fields in the same order.'];
        yield 'an unknown field' => [static fn() => self::define(self::lookup(['a', 'x'])), 'A lookup needs filterable fields of the type itself, and "x" is none.'];
        yield 'a field that is not filterable' => [static fn() => self::define(self::lookup(['a', 'plain'])), 'A lookup needs filterable fields of the type itself, and "plain" is none.'];
        yield 'a structure' => [static fn() => self::define(self::lookup(['a', 'place'])), 'A lookup needs filterable fields of the type itself, and "place" is none.'];
        yield 'too much text' => [static fn() => self::define(self::lookup(['long', 'longer', 'last'], 'ref')), 'The fields of a lookup can have 650 characters together.'];
    }

    public function testAsManyAsAllowedCanBeBuilt(): void
    {
        // WHEN
        $lookups = new Lookups(...array_map(static fn(int $number): Lookup => self::lookup(['a', 'b' . $number, 'c'], 'd'), range(1, 8)));

        // THEN
        self::assertSame(range(0, 7), array_keys(iterator_to_array($lookups)));
    }

    public function testBothAreNumberedWhateverTheyWereCalled(): void
    {
        // WHEN
        $compared = new ComparedFields(...['x' => new FieldName('a'), 'y' => new FieldName('b')]);
        $lookups = new Lookups(...['x' => self::lookup(['a', 'b']), 'y' => self::lookup(['b', 'a'])]);

        // THEN
        self::assertSame([[0, 1], [0, 1]], [array_keys(iterator_to_array($compared)), array_keys(iterator_to_array($lookups))]);
    }

    /** @param non-empty-list<string> $equal */
    private static function lookup(array $equal, ?string $sort = null): Lookup
    {
        return new Lookup(new ComparedFields(...array_map(static fn(string $name): FieldName => new FieldName($name), $equal)), $sort === null ? null : new FieldName($sort));
    }

    private static function define(Lookup $lookup): TypeDefinition
    {
        $read = new TypeDefinitionParser()->parse(self::withLookups([]));

        return new TypeDefinition($read->name, $read->description, $read->fields, lookups: new Lookups($lookup));
    }

    /**
     * @param list<mixed> $lookups
     * @param list<\stdClass>|null $fields
     */
    private static function withLookups(array $lookups, ?array $fields = null): string
    {
        return self::document(['lookups' => $lookups, 'fields' => $fields ?? [
            ...array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'integer', 'filterable' => true]), ['a', 'b', 'c']),
            ...array_map(static fn(string $name, int $length): \stdClass => self::field(['name' => $name, 'max_length' => $length, 'filterable' => true]), ['long', 'longer', 'last', 'exact'], [255, 255, 105, 140]),
            self::field(['name' => 'kind', 'kind' => 'choice', 'options' => ['a'], 'filterable' => true]),
            self::field(['name' => 'ref', 'kind' => 'reference', 'to' => 'other']),
            self::field(['name' => 'plain', 'kind' => 'integer']),
            self::field(['name' => 'place', 'kind' => 'structure', 'fields' => [self::field(['name' => 'city', 'max_length' => 50, 'filterable' => true])]]),
        ]]);
    }

    /** @return list<list<string>> */
    private static function names(TypeDefinition $definition): array
    {
        return array_map(static fn(Lookup $lookup): array => array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($lookup->fields(), false)), iterator_to_array($definition->lookups, false));
    }
}
