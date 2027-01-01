<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\Exception\ValueNotValid;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Lookups;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\UniqueRules;
use PHPUnit\Framework\Attributes\DataProvider;

final class UniqueRulesTest extends DefinitionTestCase
{
    public function testADefinitionKeepsWhatIsUnique(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();

        // WHEN
        $definition = $parser->parse(self::withUnique([['a'], ['b', 'a', 'c']]));

        // THEN
        self::assertSame([['a'], ['b', 'a', 'c']], self::names($definition));
        self::assertStringContainsString('"unique":[["a"],["b","a","c"]]', $parser->write($definition));
        self::assertTrue($parser->parse($parser->write($definition))->equals($definition));
        self::assertFalse($parser->parse(self::withUnique([['a']]))->equals($definition));
    }

    public function testOtherLookupsLeaveItAlone(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();
        $definition = $parser->parse(self::withUnique([['a']]));

        // WHEN
        $lookups = $parser->parseLookups($definition, '{"lookups": [{"equal": ["a", "b"]}]}');

        // THEN
        self::assertSame([['a']], self::names($definition->withLookups($lookups)));
    }

    public function testNothingHasToBeUnique(): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();

        // WHEN
        $definition = $parser->parse(self::document([]));

        // THEN
        self::assertCount(0, $definition->unique);
        self::assertStringNotContainsString('unique', $parser->write($definition));
    }

    /**
     * @param list<mixed> $unique
     * @param list<string> $expected
     */
    #[DataProvider('refused')]
    public function testItSaysWhatIsWrong(array $unique, array $expected, ?string $message = null): void
    {
        // WHEN
        $refusal = self::assertRefused($expected, self::withUnique($unique));

        // THEN
        self::assertSame($message ?? $refusal->findings->errors[0]->message, $refusal->findings->errors[0]->message);
    }

    /** @return iterable<string, array{0: list<mixed>, 1: list<string>, 2?: string}> */
    public static function refused(): iterable
    {
        yield 'an unknown field' => [[['a', 'x'], ['y']], ['/unique/0/1 definition.no_unique_field', '/unique/1/0 definition.no_unique_field'], 'The type itself has no filterable field "x".'];
        yield 'a field that is not filterable' => [[['plain']], ['/unique/0/0 definition.no_unique_field']];
        yield 'a structure and a field in it' => [[['place'], ['city']], ['/unique/0/0 definition.no_unique_field', '/unique/1/0 definition.no_unique_field']];
        yield 'a field twice' => [[['a', 'b', 'a']], ['/unique/0/2 definition.duplicate_unique_field'], 'The field "a" is named here already.'];
        yield 'the same twice, in any order' => [[['c'], ['a', 'b'], ['a'], ['b', 'a']], ['/unique/3 definition.duplicate_unique'], 'It has the same fields as entry 1.'];
        yield 'too much text' => [[['long', 'longer', 'much']], ['/unique/0 definition.too_much_unique_text'], 'The fields named here can have 650 characters together, counted as for "filterable"; these have 651.'];
        yield 'too many fields' => [[['a', 'b', 'c', 'long']], ['/unique/0 schema.maxItems']];
        yield 'no field' => [[[]], ['/unique/0 schema.minItems']];
        yield 'no list' => [['a'], ['/unique/0 schema.type']];
        yield 'too many' => [[['a'], ['b'], ['c'], ['a', 'b'], ['a', 'c'], ['b', 'c'], ['a', 'b', 'c'], ['long'], ['longer']], ['/unique schema.maxItems']];
    }

    public function testAsMuchAsAllowedIsAccepted(): void
    {
        // WHEN
        $definition = new TypeDefinitionParser()->parse(self::withUnique([['long', 'longer', 'enough'], ['a'], ['b'], ['c'], ['a', 'b'], ['a', 'c'], ['b', 'c'], ['a', 'b', 'c']]));

        // THEN
        self::assertCount(8, $definition->unique);
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('impossible')]
    public function testWhatCannotBeUniqueCannotBeBuilt(\Closure $build, string $message): void
    {
        // THEN
        $this->expectExceptionObject(new ValueNotValid($message));

        // WHEN
        $build();
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function impossible(): iterable
    {
        yield 'no field' => [static fn() => new UniqueFields(), 'Between 1 and 3 fields are unique together.'];
        yield 'four fields' => [static fn() => self::together('a', 'b', 'c', 'd'), 'Between 1 and 3 fields are unique together.'];
        yield 'a field twice' => [static fn() => self::together('a', 'b', 'a'), 'Fields that are unique together are named once.'];
        yield 'nine' => [static fn() => new UniqueRules(...array_map(static fn(int $number): UniqueFields => self::together('a' . $number), range(1, 9))), 'A type has at most 8 entries in "unique".'];
        yield 'the same twice' => [static fn() => new UniqueRules(self::together('a', 'b'), self::together('a'), self::together('b', 'a')), 'The same fields are unique together twice.'];
        yield 'an unknown field' => [static fn() => self::define(self::together('a', 'x')), 'Only filterable fields of the type itself can be unique, and "x" is none.'];
        yield 'a field that is not filterable' => [static fn() => self::define(self::together('plain')), 'Only filterable fields of the type itself can be unique, and "plain" is none.'];
        yield 'a structure' => [static fn() => self::define(self::together('place')), 'Only filterable fields of the type itself can be unique, and "place" is none.'];
        yield 'too much text' => [static fn() => self::define(self::together('long', 'longer', 'much')), \sprintf('Fields that are unique together can have %d characters.', Lookups::MAX_CHARACTERS)];
    }

    public function testBothAreNumberedWhateverTheyWereCalled(): void
    {
        // WHEN
        $fields = new UniqueFields(...['x' => new FieldName('b'), 'y' => new FieldName('a')]);
        $rules = new UniqueRules(...['x' => $fields, 'y' => self::together('a')]);

        // THEN
        self::assertSame([[0, 1], [0, 1]], [array_keys(iterator_to_array($fields)), array_keys(iterator_to_array($rules))]);
        self::assertSame(['b', 2], [$fields->first()->value, \count($fields)]);
    }

    private static function together(string ...$names): UniqueFields
    {
        return new UniqueFields(...array_map(static fn(string $name): FieldName => new FieldName($name), $names));
    }

    private static function define(UniqueFields $fields): TypeDefinition
    {
        $read = new TypeDefinitionParser()->parse(self::withUnique([]));

        return new TypeDefinition($read->name, $read->description, $read->fields, unique: new UniqueRules($fields));
    }

    /** @param list<mixed> $unique */
    private static function withUnique(array $unique): string
    {
        return self::document(['unique' => $unique, 'fields' => [
            ...array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'integer', 'filterable' => true]), ['a', 'b', 'c']),
            ...array_map(static fn(string $name, int $length): \stdClass => self::field(['name' => $name, 'max_length' => $length, 'filterable' => true]), ['long', 'longer', 'much', 'enough'], [255, 255, 141, 140]),
            self::field(['name' => 'plain', 'kind' => 'integer']),
            self::field(['name' => 'place', 'kind' => 'structure', 'fields' => [self::field(['name' => 'city', 'max_length' => 50, 'filterable' => true])]]),
        ]]);
    }

    /** @return list<list<string>> */
    private static function names(TypeDefinition $definition): array
    {
        return array_map(static fn(UniqueFields $fields): array => array_map(static fn(FieldName $name): string => $name->value, iterator_to_array($fields, false)), iterator_to_array($definition->unique, false));
    }
}
