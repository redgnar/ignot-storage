<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Application\Objects\ListParameters;
use App\Application\PageSize;
use App\Domain\Types\TypeName;
use App\Tests\Application\Access\Readers;
use App\Tests\Conformance\ObjectsConformanceTestCase;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** Prints what it measured: the times depend on the machine, so only what is found is asserted. */
final class MillionSearchedTest extends ObjectsConformanceTestCase
{
    private const int OBJECTS = 1_000_000;

    /** The filter of a request, how many objects the first page of 50 has, and the filter of the profile. */
    private const array LISTS = [
        'one has it' => ["name contains 'laka 1234567 '", 1],
        'a hundred have it' => ["name contains 'laka 12345'", 50],
        'everybody has it' => ["name contains 'handler'", 50],
        'nobody has it' => ["name contains 'nobody has it'", 0],
        'nobody is without it' => ["not (name contains 'handler')", 0],
        'one has it in a structure' => ["address.city contains 'laka 1234567 '", 1],
        'nobody has it in a structure' => ["address.city contains 'nobody has it'", 0],
        'one has it in a list' => ["words contains 'laka 1234567 '", 1],
        'a hundred have it in a list' => ["words contains 'laka 12345'", 50],
        'everybody has it in a list' => ["words contains 'handler'", 50],
        'nobody has it in a list' => ["words contains 'nobody has it'", 0],
        'one has it here or there' => ["name contains 'laka 1234567 ' or address.city contains 'laka 1234567 '", 1],
        'nobody of a tenth has it' => ["place == 3 and name contains 'nobody has it'", 0],
        'one has it, in a profile' => ['', 1, "name contains 'laka 1234567 '"],
        'nobody has it of what a profile shows' => ["name contains 'nobody has it'", 0, 'place == 3'],
    ];

    public function testAPartIsLookedForInAMillionTexts(): void
    {
        // GIVEN
        $this->define('contract', self::fields(false));
        $this->fill();

        // WHEN
        // That of the kernel keeps every statement for its profiler.
        $connection = $this->otherConnection();
        $start = microtime(true);
        $this->changeType(self::definitionOf('contract', self::fields(true)), $connection);
        self::measured('three fields become searchable', '', $start);
        $connection->close();

        // THEN
        $list = $this->listObjects(self::reader($this->connection, 60));

        foreach (self::LISTS as $what => $case) {
            foreach (['id', 'number', '-number'] as $sort) {
                $start = microtime(true);
                $page = $list(Readers::with(['contract' => $case[2] ?? []]), new TypeName('contract'), new ListParameters('name', $case[0], $sort, '', new PageSize(50)));
                self::measured($what, $sort, $start);
                self::assertCount($case[1], $page->objects, $what);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private static function fields(bool $searchable): array
    {
        $text = ['kind' => 'text', 'max_length' => 60, 'searchable' => $searchable];

        return [
            ['name' => 'name'] + $text,
            ['name' => 'number', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'place', 'kind' => 'integer', 'filterable' => true],
            ['name' => 'address', 'kind' => 'structure', 'fields' => [['name' => 'city', 'classification' => 'public', 'description' => 'A field.'] + $text]],
            ['name' => 'words', 'kind' => 'list', 'of' => $text],
        ];
    }

    private function fill(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::OBJECTS));
        }

        $id = \sprintf('CAST(%s AS %s)', $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", 'CAST(100000000000 + n AS CHAR(12))'), $platform->getGuidTypeDeclarationSQL([]));
        // Some 30 characters, in another order than the ids.
        $text = $platform->getConcatExpression("'Händler Łąka '", 'CAST(1000000 + n * 7919 % 1000003 AS CHAR(7))', "' & Söhne'");
        $numbers = \sprintf('WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d)', self::OBJECTS);
        $tables = [
            'data_contract_objects (id, rev, created_at, created_by, updated_at, updated_by)' => "$id, 1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody'",
            'data_contract_v1 (id, name, number, place)' => "$id, $text, n * 1009 % 1000003, n % 10",
            'data_contract_v1_address (parent_id, city)' => "$id, $text",
            'data_contract_v1_words (parent_id, _position, value)' => "$id, 0, $text",
        ];

        foreach ($tables as $table => $values) {
            $this->connection->executeStatement(\sprintf('INSERT INTO %s %s SELECT %s FROM numbers', $table, $numbers, $values));
        }

        foreach ($platform instanceof SQLitePlatform ? [] : array_keys($tables) as $table) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s %s', $platform instanceof AbstractMySQLPlatform ? 'TABLE' : '', strstr($table, ' ', true)))->free();
        }
    }

    private static function measured(string $what, string $sort, float $start): void
    {
        fwrite(\STDERR, \sprintf("\n%-40s by %-8s %8.2f s\n", $what, $sort, microtime(true) - $start));
    }
}
