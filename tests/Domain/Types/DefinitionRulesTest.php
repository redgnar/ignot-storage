<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

use App\Domain\Types\TypeDefinitionParser;
use PHPUnit\Framework\Attributes\DataProvider;

final class DefinitionRulesTest extends DefinitionTestCase
{
    public function testItRefusesANameUsedTwice(): void
    {
        // GIVEN
        $fields = [self::field(['name' => 'a']), self::field(['name' => 'b']), self::field(['name' => 'b']), self::field(['name' => 'b'])];

        // WHEN
        $refusal = self::assertRefused(
            ['/fields/2/name definition.duplicate_name', '/fields/3/name definition.duplicate_name'],
            self::document(['fields' => $fields]),
        );

        // THEN
        self::assertSame('"b" is already the name of field 1.', $refusal->findings->errors[1]->message);
    }

    #[DataProvider('reserved')]
    public function testItRefusesAReservedName(string $name): void
    {
        // WHEN
        $refusal = self::assertRefused(['/fields/0/name definition.reserved_name'], self::document(['fields' => [self::field(['name' => $name])]]));

        // THEN
        self::assertSame(\sprintf('"%s" is reserved by the store.', $name), $refusal->findings->errors[0]->message);
    }

    /** @return iterable<string, array{string}> */
    public static function reserved(): iterable
    {
        foreach (['id', 'parent_id', 'pkey', 'a_pkey', 'owner_id', 'archived_at', 'archive_rule', 'xmin', 'xmax', 'cmin', 'cmax', 'ctid', 'tableoid', 'db_row_id', 'db_trx_id', 'db_roll_ptr', 'fts_doc_id', 'and', 'or', 'xor', 'not', 'in', 'contains', 'matches', 'starts', 'ends', 'true', 'false', 'null'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('versionedNames')]
    public function testATypeNameCannotContainAVersion(string $name): void
    {
        // WHEN
        $refusal = self::assertRefused(['/name definition.reserved_name'], self::document(['name' => $name]));

        // THEN
        self::assertSame('The name of a type cannot contain a version, such as "_v1".', $refusal->findings->errors[0]->message);
    }

    /** @return iterable<string, array{string}> */
    public static function versionedNames(): iterable
    {
        yield 'inside' => ['a_v1_b'];
        yield 'at the end' => ['a_v12'];
    }

    #[DataProvider('namesLikeAVersion')]
    public function testOnlyAWholeVersionIsRefused(string $name): void
    {
        // WHEN
        $definition = new TypeDefinitionParser()->parse(self::document(['name' => $name, 'fields' => [self::field(['name' => 'b_v1_c'])]]));

        // THEN
        self::assertSame($name, $definition->name->value);
    }

    /** @return iterable<string, array{string}> */
    public static function namesLikeAVersion(): iterable
    {
        yield 'at the start' => ['v1_order'];
        yield 'without a separator' => ['order_v1b'];
        yield 'without a number' => ['order_v'];
        yield 'as a part of a word' => ['rev1'];
    }

    public function testItLimitsHowManyFieldsAreFilterable(): void
    {
        // GIVEN
        $fields = array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'kind' => 'integer', 'filterable' => $number !== 1]), range(1, 35));

        // WHEN
        $accepted = self::parse(\array_slice($fields, 0, 33));
        $refusal = self::assertRefused(['/fields/33/filterable definition.too_many_filterable'], self::document(['fields' => $fields]));

        // THEN
        self::assertCount(33, $accepted->fields);
        self::assertSame('At most 32 fields can be filterable, and every reference is.', $refusal->findings->errors[0]->message);
        self::assertTrue($refusal->findings->errors[0]->input);
    }

    public function testItLimitsHowManyFieldsAreSearchable(): void
    {
        // GIVEN
        $fields = array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'max_length' => 255, 'searchable' => $number !== 1]), range(1, 35));

        // WHEN
        $accepted = self::parse(\array_slice($fields, 0, 33));
        $refusal = self::assertRefused(['/fields/33/searchable definition.too_many_searchable'], self::document(['fields' => $fields]));

        // THEN
        self::assertCount(33, $accepted->fields);
        self::assertSame('At most 32 fields can be searchable.', $refusal->findings->errors[0]->message);
        self::assertTrue($refusal->findings->errors[0]->input);
    }

    public function testATextThatIsTooLongToSearchIsNamedWhereverItIs(): void
    {
        // GIVEN
        $long = ['max_length' => 256, 'searchable' => true];
        $inner = (array) self::field(['name' => 'a'] + $long);
        $fields = [
            self::field(['name' => 'place', 'kind' => 'structure', 'fields' => [$inner]]),
            self::field(['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text'] + $long]),
            self::field(['name' => 'parts', 'kind' => 'list', 'of' => ['kind' => 'structure', 'fields' => [$inner]]]),
        ];

        // WHEN
        $refusal = self::assertRefused([
            '/fields/0/fields/0/max_length definition.too_long_to_search',
            '/fields/1/of/max_length definition.too_long_to_search',
            '/fields/2/of/fields/0/max_length definition.too_long_to_search',
        ], self::document(['fields' => $fields]));

        // THEN
        self::assertSame(['A searchable text needs a max_length of at most 255.', 256], [$refusal->findings->errors[0]->message, $refusal->findings->errors[0]->input]);
    }

    public function testItLimitsHowMuchTextIsFilterable(): void
    {
        // GIVEN
        $fields = [
            self::field(['name' => 'long', 'max_length' => 5000]),
            self::field(['name' => 'plain', 'kind' => 'choice', 'options' => ['a']]),
            self::field(['name' => 'number', 'kind' => 'integer', 'filterable' => true]),
            self::field(['name' => 'day', 'kind' => 'date', 'filterable' => true]),
            self::field(['name' => 'choice', 'kind' => 'choice', 'options' => ['a'], 'filterable' => true]),
            ...array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'max_length' => 255, 'filterable' => true]), range(1, 5)),
        ];

        // WHEN
        $accepted = self::parse([...$fields, self::field(['name' => 'last', 'max_length' => 161, 'filterable' => true])]);
        $refusal = self::assertRefused(
            ['/fields definition.too_much_filterable_text'],
            self::document(['fields' => [...$fields, self::field(['name' => 'last', 'max_length' => 162, 'filterable' => true])]]),
        );

        // THEN
        self::assertCount(11, $accepted->fields);
        self::assertSame(
            'Filterable texts, by max_length, choices, at 64 each, and references, at 36 each, can have 1500 characters together; these have 1501.',
            $refusal->findings->errors[0]->message,
        );
    }
}
