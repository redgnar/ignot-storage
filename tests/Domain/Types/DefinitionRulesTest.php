<?php

declare(strict_types=1);

namespace App\Tests\Domain\Types;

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
        foreach (['id', 'owner_id', 'archived_at', 'archive_rule', 'xmin', 'xmax', 'cmin', 'cmax', 'ctid', 'tableoid', 'db_row_id', 'db_trx_id', 'db_roll_ptr', 'fts_doc_id', 'and', 'or', 'xor', 'not', 'in', 'contains', 'matches', 'starts', 'ends', 'true', 'false', 'null'] as $name) {
            yield $name => [$name];
        }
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
        self::assertSame('At most 32 fields can be filterable.', $refusal->findings->errors[0]->message);
        self::assertTrue($refusal->findings->errors[0]->input);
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
            ...array_map(static fn(int $number): \stdClass => self::field(['name' => 'f' . $number, 'max_length' => 255, 'filterable' => true]), range(1, 11)),
        ];

        // WHEN
        $accepted = self::parse([...$fields, self::field(['name' => 'last', 'max_length' => 131, 'filterable' => true])]);
        $refusal = self::assertRefused(
            ['/fields definition.too_much_filterable_text'],
            self::document(['fields' => [...$fields, self::field(['name' => 'last', 'max_length' => 132, 'filterable' => true])]]),
        );

        // THEN
        self::assertCount(17, $accepted->fields);
        self::assertSame(
            'Filterable texts, by max_length, and choices, at 64 each, can have 3000 characters together; these have 3001.',
            $refusal->findings->errors[0]->message,
        );
    }

    public function testARepeatedOptionNamesTheFirstOne(): void
    {
        // WHEN
        $refusal = self::assertRefused(
            ['/fields/0/options/2 definition.duplicate_option', '/fields/0/options/3 definition.duplicate_option'],
            self::document(['fields' => [self::field(['kind' => 'choice', 'options' => ['a', 'b', 'b', 'b']])]]),
        );

        // THEN
        self::assertSame('It is the same as option 1.', $refusal->findings->errors[1]->message);
    }

    public function testAnExternalAddressIsNotFilterable(): void
    {
        // WHEN
        $refusal = self::assertRefused(
            ['/fields/0/filterable definition.not_filterable'],
            self::document(['fields' => [self::field(['kind' => 'external_address', 'filterable' => true])]]),
        );

        // THEN
        self::assertTrue($refusal->findings->errors[0]->input);
    }
}
