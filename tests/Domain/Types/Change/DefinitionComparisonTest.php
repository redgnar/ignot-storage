<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types\Change;

use App\Domain\Types\Change\DefinitionComparison;
use App\Domain\Types\Change\Difference;
use App\Domain\Types\Change\DifferenceKind;
use App\Domain\Types\Change\Differences;
use App\Domain\Types\Field\Field;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeDefinitionParser;
use App\Tests\Domain\Types\DefinitionTestCase;
use Ingot\JsonPointer;
use PHPUnit\Framework\Attributes\DataProvider;

final class DefinitionComparisonTest extends DefinitionTestCase
{
    private const array CITY = ['name' => 'city', 'kind' => 'text', 'classification' => 'public', 'description' => 'A city.'];

    private const array ZIP = ['name' => 'zip', 'kind' => 'integer', 'classification' => 'public', 'description' => 'A code.'];

    /**
     * @param array<string, mixed> $former of one field
     * @param array<string, mixed> $new
     * @param list<string> $expected each a kind, a pointer and a path
     */
    #[DataProvider('members')]
    public function testEveryMemberOfAFieldIsCompared(array $former, array $new, array $expected): void
    {
        // WHEN
        $differences = DefinitionComparison::of(self::parse([self::field($former)]), self::parse([self::field($new)]));

        // THEN
        self::assertSame($expected, self::written($differences));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}> each named after a kind and a member of it */
    public static function members(): iterable
    {
        $at = static fn(string $kind, string $member): array => ["$kind /fields/0/$member status"];

        foreach (Field::SIMPLE_KINDS as $kind => $class) {
            $field = ['kind' => $kind] + match ($kind) {
                'text' => ['max_length' => 100],
                'decimal' => ['precision' => 5, 'scale' => 2],
                'choice' => ['options' => ['a']],
                'reference' => ['to' => 'unit'],
                default => [],
            };

            yield "$kind classification" => [$field, ['classification' => 'pii'] + $field, $at('Classification', 'classification')];
            yield "$kind description" => [$field, ['description' => 'Something else.'] + $field, $at('Description', 'description')];
            yield "$kind deprecated" => [$field, ['deprecated' => 'Use b.'] + $field, $at('Description', 'deprecated')];
            yield "$kind required" => [$field, ['required' => true] + $field, $at('Required', 'required')];
            yield "$kind required, not any more" => [['required' => true] + $field, $field, $at('Optional', 'required')];

            if (!\in_array($kind, ['external_address', 'reference', 'file'], true)) {
                yield "$kind filterable" => [$field, ['filterable' => true] + $field, $at('Filterable', 'filterable')];
                yield "$kind filterable, not any more" => [['filterable' => true] + $field, $field, $at('Filterable', 'filterable')];
            }

            yield "$kind another kind" => [$field, $kind === 'boolean' ? ['kind' => 'integer'] : ['kind' => 'boolean'], $at('Kind', 'kind')];
        }

        yield from self::limits('text', 'max_length', 10, 11, highest: true);
        yield from self::limits('text', 'min_length', 10, 11, highest: false);
        yield 'text max_length, none any more' => [['max_length' => 10], [], $at('WiderLimit', 'max_length')];

        foreach (['integer' => [-5, 0], 'date' => ['2026-09-30', '2026-10-01'], 'datetime' => ['2026-09-30T10:00:00Z', '2026-09-30T11:00:00Z'], 'decimal' => [1.5, 2]] as $kind => [$low, $high]) {
            $digits = $kind === 'decimal' ? ['precision' => 5, 'scale' => 2] : [];

            foreach (['min' => false, 'max' => true] as $member => $highest) {
                yield from self::limits($kind, $member, $low, $high, $highest, $digits);
                yield "$kind $member, new" => [['kind' => $kind] + $digits, ['kind' => $kind, $member => $low] + $digits, $at('NarrowerLimit', $member)];
                yield "$kind $member, none any more" => [['kind' => $kind, $member => $low] + $digits, ['kind' => $kind] + $digits, $at('WiderLimit', $member)];
            }
        }

        yield 'datetime min, the same moment' => [['kind' => 'datetime', 'min' => '2026-09-30T10:00:00Z'], ['kind' => 'datetime', 'min' => '2026-09-30T12:00:00+02:00'], []];

        foreach (['precision' => 6, 'scale' => 3] as $member => $value) {
            $field = ['kind' => 'decimal', 'precision' => 5, 'scale' => 2];
            yield "decimal $member" => [$field, [$member => $value] + $field, $at('Digits', $member)];
        }

        $options = static fn(string ...$options): array => ['kind' => 'choice', 'options' => $options];
        yield 'choice options, one more in the middle' => [$options('a', 'b'), $options('a', 'c', 'b'), $at('WiderLimit', 'options')];
        yield 'choice options, one less' => [$options('a', 'b'), $options('b'), $at('NarrowerLimit', 'options')];
        yield 'choice options, another one' => [$options('a', 'b'), $options('a', 'c'), $at('NarrowerLimit', 'options')];
        yield 'choice options, in another order' => [$options('a', 'b'), $options('b', 'a'), $at('Order', 'options')];
        yield 'choice options, equal as numbers' => [$options('1'), $options('01'), $at('NarrowerLimit', 'options')];

        yield 'reference to' => [['kind' => 'reference', 'to' => 'unit'], ['kind' => 'reference', 'to' => 'book'], $at('Target', 'to')];
        yield 'reference on_delete' => [['kind' => 'reference', 'to' => 'unit'], ['kind' => 'reference', 'to' => 'unit', 'on_delete' => 'clear'], $at('OnDelete', 'on_delete')];

        $media = static fn(string ...$types): array => ['kind' => 'file'] + ($types === [] ? [] : ['media_types' => $types]);
        yield 'file media_types, one more' => [$media('a/a'), $media('b/b', 'a/a'), $at('WiderLimit', 'media_types')];
        yield 'file media_types, one less' => [$media('a/a', 'b/b'), $media('a/a'), $at('NarrowerLimit', 'media_types')];
        yield 'file media_types, in another order' => [$media('a/a', 'b/b'), $media('b/b', 'a/a'), $at('Order', 'media_types')];
        yield 'file media_types, every one' => [$media('a/a'), $media(), $at('WiderLimit', 'media_types')];
        yield 'file media_types, not every one' => [$media(), $media('a/a'), $at('NarrowerLimit', 'media_types')];
        yield 'file media_types, still every one' => [$media(), $media(), []];
        yield from self::limits('file', 'max_size', 10, 11, highest: true);

        $structure = static fn(array ...$fields): array => ['kind' => 'structure', 'fields' => $fields];
        yield 'structure classification' => [$structure(self::CITY), ['classification' => 'pii'] + $structure(self::CITY), $at('Classification', 'classification')];
        yield 'structure deprecated' => [$structure(self::CITY), ['deprecated' => 'Use b.'] + $structure(self::CITY), $at('Description', 'deprecated')];
        yield 'structure description' => [$structure(self::CITY), ['description' => 'Other.'] + $structure(self::CITY), $at('Description', 'description')];
        yield 'structure required' => [$structure(self::CITY), ['required' => true] + $structure(self::CITY), $at('Required', 'required')];
        yield 'structure another kind' => [$structure(self::CITY), ['kind' => 'integer'], $at('Kind', 'kind')];
        yield 'structure fields, one more' => [$structure(self::CITY), $structure(self::CITY, self::ZIP), ['Field /fields/0/fields/1 status.zip']];
        yield 'structure fields, one more that is required' => [$structure(self::CITY), $structure(['required' => true] + self::ZIP, self::CITY), ['RequiredField /fields/0/fields/0/required status.zip']];
        yield 'structure fields, one less' => [$structure(self::CITY, self::ZIP), $structure(self::ZIP), ['Removal /fields/0/fields status.city']];
        yield 'structure fields, in another order' => [$structure(self::CITY, self::ZIP), $structure(self::ZIP, self::CITY), ['Order /fields/0/fields status']];
        yield 'structure fields, another limit' => [$structure(self::ZIP), $structure(['min' => 1] + self::ZIP), ['NarrowerLimit /fields/0/fields/0/min status.zip']];

        $list = static fn(array $of): array => ['kind' => 'list', 'of' => $of];
        $entry = static fn(array ...$fields): array => $list(['kind' => 'structure', 'fields' => $fields]);
        yield 'list classification' => [$list(['kind' => 'integer']), ['classification' => 'pii'] + $list(['kind' => 'integer']), $at('Classification', 'classification')];
        yield 'list deprecated' => [$list(['kind' => 'integer']), ['deprecated' => 'Use b.'] + $list(['kind' => 'integer']), $at('Description', 'deprecated')];
        yield 'list description' => [$list(['kind' => 'integer']), ['description' => 'Other.'] + $list(['kind' => 'integer']), $at('Description', 'description')];
        yield 'list required' => [['required' => true] + $list(['kind' => 'integer']), $list(['kind' => 'integer']), $at('Optional', 'required')];
        yield from self::limits('list', 'max_items', 10, 11, highest: true, others: $list(['kind' => 'integer']));
        yield 'list of, another kind' => [$list(['kind' => 'integer']), $list(['kind' => 'text']), $at('Kind', 'of/kind')];
        yield 'list of, filterable' => [$list(['kind' => 'integer']), $list(['kind' => 'integer', 'filterable' => true]), $at('Filterable', 'of/filterable')];
        yield 'list of, a wider limit' => [$list(['kind' => 'integer', 'max' => 1]), $list(['kind' => 'integer']), $at('WiderLimit', 'of/max')];
        yield 'list of, one more field' => [$entry(self::CITY), $entry(self::CITY, self::ZIP), ['Field /fields/0/of/fields/1 status.zip']];
        yield 'list of, one less field' => [$entry(self::CITY, self::ZIP), $entry(self::CITY), ['Removal /fields/0/of/fields status.zip']];

        yield 'text searchable' => [['kind' => 'text', 'max_length' => 9], ['kind' => 'text', 'max_length' => 9, 'searchable' => true], $at('Searchable', 'searchable')];
        yield 'text searchable, not any more' => [['kind' => 'text', 'max_length' => 9, 'searchable' => true], ['kind' => 'text', 'max_length' => 9], $at('Searchable', 'searchable')];

        yield 'two complaints about one field' => [[], ['kind' => 'integer', 'required' => true], ['Required /fields/0/required status', 'Kind /fields/0/kind status']];
    }

    /**
     * @param array<string, mixed> $others
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}>
     */
    private static function limits(string $kind, string $member, int|float|string $low, int|float|string $high, bool $highest, array $others = []): iterable
    {
        [$lower, $higher] = [[$member => $low, 'kind' => $kind] + $others, [$member => $high, 'kind' => $kind] + $others];

        yield "$kind $member, higher" => [$lower, $higher, [($highest ? 'WiderLimit' : 'NarrowerLimit') . " /fields/0/$member status"]];
        yield "$kind $member, lower" => [$higher, $lower, [($highest ? 'NarrowerLimit' : 'WiderLimit') . " /fields/0/$member status"]];
    }

    public function testNoMemberOfAFieldIsForgotten(): void
    {
        // GIVEN
        $cases = array_keys(iterator_to_array(self::members()));
        // The first two are what makes it the same field, and a reference is always filterable.
        $without = ['name', 'filterable of external_address', 'filterable of file', 'filterable of reference'];
        $missing = [];

        // WHEN
        foreach (Field::KINDS as $kind => $class) {
            foreach (new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                $member = strtolower((string) preg_replace('/[A-Z]/', '_$0', $property->getName()));

                if (array_intersect([$member, "$member of $kind"], $without) === [] && !array_any($cases, static fn(string $case): bool => preg_match("/^$kind $member\\b/", $case) === 1)) {
                    $missing[] = "$kind $member";
                }
            }
        }

        // THEN
        self::assertSame([], $missing);
    }

    /** @param list<string> $expected */
    #[DataProvider('definitions')]
    public function testEveryPartOfADefinitionIsCompared(string $former, string $new, array $expected): void
    {
        // GIVEN
        $parser = new TypeDefinitionParser();

        // WHEN
        $differences = DefinitionComparison::of($parser->parse($former), $parser->parse($new));

        // THEN
        self::assertSame($expected, self::written($differences));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function definitions(): iterable
    {
        $fields = array_map(static fn(string $name): \stdClass => self::field(['name' => $name, 'kind' => 'integer', 'filterable' => true]), ['a', 'b', 'c']);
        $some = static fn(int ...$which): string => self::document(['fields' => array_map(static fn(int $one): \stdClass => $fields[$one], $which)]);
        $all = ['fields' => $fields];
        $lookups = static fn(string ...$names): string => self::document($all + ['lookups' => [['equal' => $names]]]);
        $unique = static fn(string $name): string => self::document($all + ['unique' => [[$name]]]);

        yield 'nothing' => [$some(0, 1), $some(0, 1), []];
        yield 'description' => [self::document([]), self::document(['description' => 'Other.']), ['Description /description']];
        yield 'versioned' => [self::document([]), self::document(['versioned' => true]), ['Option /versioned']];
        yield 'audited' => [self::document([]), self::document(['audited' => true]), ['Option /audited']];
        yield 'erasable' => [self::document(['erasable' => true]), self::document([]), ['Option /erasable']];
        yield 'a field in the middle is no other order' => [$some(0, 2), $some(0, 1, 2), ['Field /fields/1 b']];
        yield 'nor is one that goes' => [$some(0, 1, 2), $some(0, 2), ['Removal /fields b']];
        yield 'another name' => [$some(0, 1), $some(0, 2), ['Field /fields/1 c', 'Removal /fields b']];
        yield 'another order' => [$some(0, 1), $some(1, 0), ['Order /fields']];
        yield 'another order and a new one' => [$some(0, 1), $some(1, 2, 0), ['Field /fields/1 c', 'Order /fields']];
        yield 'a lookup' => [self::document($all), $lookups('a', 'b'), ['Lookups /lookups']];
        yield 'another lookup' => [$lookups('a', 'b'), $lookups('b', 'a'), ['Lookups /lookups']];
        yield 'a lookup of a field that is new too' => [$some(0, 1), $lookups('a', 'c'), ['Field /fields/2 c', 'Lookups /lookups']];
        yield 'the same lookup' => [$lookups('a', 'b'), $lookups('a', 'b'), []];
        yield 'a unique field' => [self::document($all), $unique('a'), ['Unique /unique']];
        yield 'another unique field' => [$unique('a'), $unique('b'), ['Unique /unique']];
        yield 'the same unique field' => [$unique('a'), $unique('a'), []];
        yield 'a lookup, and more' => [self::document($all), self::document($all + ['description' => 'Other.', 'lookups' => [['equal' => ['a', 'b']]]]), ['Description /description', 'Lookups /lookups']];
    }

    public function testEachKindSaysWhetherItNeedsAMigration(): void
    {
        // WHEN
        $needing = array_filter(DifferenceKind::cases(), static fn(DifferenceKind $kind): bool => $kind->needsMigration());
        $speaking = array_filter(DifferenceKind::cases(), static fn(DifferenceKind $kind): bool => !$kind->makesAVersion());

        // THEN
        self::assertSame(['RequiredField', 'Removal', 'Kind', 'Required', 'NarrowerLimit', 'Digits', 'Target', 'OnDelete', 'Option'], array_column($needing, 'name'));
        self::assertSame(['Lookups'], array_column($speaking, 'name'));
    }

    public function testEachThatNeedsAMigrationHasAFindingOfItsOwn(): void
    {
        // GIVEN
        $differences = new Differences(...array_map(static fn(DifferenceKind $kind): Difference => new Difference($kind, JsonPointer::fromString('/' . $kind->name)), DifferenceKind::cases()));

        // WHEN
        $findings = $differences->findings();

        // THEN
        self::assertCount(\count(DifferenceKind::cases()), $differences);
        self::assertSame(
            array_map(static fn(Difference $one): string => $one->at->toString(), iterator_to_array($differences->needingMigration())),
            array_map(static fn($finding): string => $finding->pointer->toString(), $findings->errors),
        );
        self::assertSame(['definition.needs_migration'], array_values(array_unique(array_map(static fn($finding): string => $finding->code, $findings->errors))));
        self::assertCount(\count($findings), array_unique(array_map(static fn($finding): string => $finding->message, $findings->errors)));
    }

    public function testDifferencesAreNumberedWhateverTheirKeys(): void
    {
        // GIVEN
        $one = new Difference(DifferenceKind::Order, JsonPointer::root());

        // WHEN
        $differences = new Differences(...['a' => $one, 'b' => $one]);

        // THEN
        self::assertSame([0, 1], array_keys(iterator_to_array($differences)));
    }

    public function testAFindingNamesTheField(): void
    {
        // WHEN
        $differences = DefinitionComparison::of(self::two('a', 'b'), self::two('a', 'c'));

        // THEN
        self::assertSame(['The field "b": it is not there any more, and its values would be lost.'], array_map(static fn($finding): string => $finding->message, $differences->findings()->errors));
    }

    public function testWhatNeedsNoMigrationHasNoFinding(): void
    {
        // THEN
        $this->expectException(\LogicException::class);

        // WHEN
        new Difference(DifferenceKind::Order, JsonPointer::root())->finding();
    }

    private static function two(string ...$names): TypeDefinition
    {
        return self::parse(array_map(static fn(string $name): \stdClass => self::field(['name' => $name]), array_values($names)));
    }

    /** @return list<string> */
    private static function written(Differences $differences): array
    {
        return array_map(
            static fn(Difference $one): string => rtrim($one->kind->name . ' ' . $one->at->toString() . ' ' . ($one->field->value ?? '')),
            iterator_to_array($differences, false),
        );
    }
}
