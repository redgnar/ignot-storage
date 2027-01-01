<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Application\Objects\Exception\ValueTaken;
use App\Application\Types\Exception\ValuesShared;
use App\Infrastructure\Persistence\DbalFailedObjectStore;
use App\Tests\Conformance\Migrator;
use App\Tests\Conformance\ObjectsConformanceTestCase;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/** Prints what it measured: the times depend on the machine, so only what takes no time however many objects there are is asserted. */
final class MillionUniqueTest extends ObjectsConformanceTestCase
{
    private const int OBJECTS = 1_000_000;

    private const array FIELDS = [
        ['name' => 'number', 'kind' => 'text', 'max_length' => 30, 'filterable' => true],
        ['name' => 'unit', 'kind' => 'text', 'max_length' => 30, 'filterable' => true],
        ['name' => 'file_number', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'pair', 'kind' => 'integer', 'filterable' => true],
        ['name' => 'few', 'kind' => 'integer', 'filterable' => true],
    ];

    public function testValuesOfAMillionObjectsBecomeUnique(): void
    {
        // GIVEN
        $this->define('contract', self::FIELDS);
        $this->fill();

        // WHEN
        self::assertSame(10, self::measured('refused, every value is shared by two', function (): int {
            try {
                $this->changeType(self::definitionOf('contract', self::FIELDS, unique: [['number'], ['pair']]));

                return 0;
            } catch (ValuesShared $refusal) {
                return \count($refusal->values);
            }
        }));
        self::measured('the number becomes unique', fn() => $this->changeType(self::definitionOf('contract', self::FIELDS, unique: [['number']])));
        self::measured('two fields become unique together', fn() => $this->changeType(self::definitionOf('contract', self::FIELDS, unique: [['number'], ['unit', 'file_number']])));
        $start = microtime(true);

        foreach (range(1, 100) as $number) {
            $this->write($this->connection, 'contract', 5_000_000 + $number, \sprintf('{"number":"free %1$d","unit":"unit 7","file_number":%2$d}', $number, 10_000_000 + $number));

            try {
                $this->write($this->connection, 'contract', 6_000_000 + $number, \sprintf('{"number":"number %d","unit":"unit 7","file_number":%d}', 1_000_000 + $number * 9973, 20_000_000 + $number));
                self::fail('It was accepted.');
            } catch (ValueTaken) {
            }
        }

        $milliseconds = (microtime(true) - $start) * 1000 / 200;
        fwrite(\STDERR, \sprintf("\na write, taken or refused %.1f ms\n", $milliseconds));

        // THEN
        self::assertLessThan(100, $milliseconds);

        // GIVEN
        $migrator = new Migrator($this->connection);
        $id = $migrator->start(['name' => 'contract', 'description' => 'A contract.', 'fields' => array_map(self::described(...), \array_slice(self::FIELDS, 1))], [['remove' => ['field' => 'number']]]);
        $migration = $migrator->find('contract', $id);
        $failed = new DbalFailedObjectStore($this->connection);
        $this->connection->executeStatement('CREATE TABLE data_contract_v2 AS SELECT * FROM data_contract_v1');

        foreach ([100_000 => [['few'], ['unit', 'file_number']], self::OBJECTS => [['pair']]] as $expected => $unique) {
            // WHEN
            $failed->startOver($migration);
            $definition = self::definitionOf('contract', self::FIELDS, unique: $unique);
            $found = $portions = 0;
            $longest = 0.0;
            self::measured(\sprintf('%d objects that share a value fail in a migration', $expected), function () use ($migrator, $migration, $definition, $failed, &$found, &$portions, &$longest): void {
                do {
                    $start = microtime(true);
                    $shared = $migrator->tables->shared($migration, $definition, 5_000);
                    $this->connection->transactional(static fn() => $failed->add($migration, $shared));
                    $found += \count($shared);

                    if ($portions++ > 0) {
                        $longest = max($longest, microtime(true) - $start);
                    }
                } while (\count($shared) > 0);
            });
            fwrite(\STDERR, \sprintf("\n%d portions, the longest after the first %.2f s\n", $portions, $longest));

            // THEN
            self::assertSame($expected, $found);
        }

        $this->connection->executeStatement('DROP TABLE data_contract_v2');
        $this->connection->executeStatement('DROP TABLE data_contract_rejected');
        $migrator->abandon('contract', $id);
        $migrator->run();
    }

    private function fill(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::OBJECTS));
        }

        $id = \sprintf('CAST(%s AS %s)', $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", 'CAST(100000000000 + n AS CHAR(12))'), $platform->getGuidTypeDeclarationSQL([]));

        foreach ([
            'data_contract_objects (id, rev, created_at, created_by, updated_at, updated_by)' => "$id, 1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody'",
            'data_contract_v1 (id, number, unit, file_number, pair, few)' => \sprintf('%s, %s, %s, n, n / 2, CASE WHEN n <= 100000 THEN (n + 1) / 2 ELSE n END', $id, $platform->getConcatExpression("'number '", 'CAST(1000000 + n AS CHAR(7))'), $platform->getConcatExpression("'unit '", 'CAST(n % 10 AS CHAR(1))')),
        ] as $table => $values) {
            $this->connection->executeStatement(\sprintf('INSERT INTO %s WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d) SELECT %s FROM numbers', $table, self::OBJECTS, $platform instanceof AbstractMySQLPlatform ? str_replace(['n / 2', '(n + 1) / 2'], ['n DIV 2', '(n + 1) DIV 2'], $values) : $values));
        }

        foreach ($platform instanceof SQLitePlatform ? [] : ['data_contract_objects', 'data_contract_v1'] as $table) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s %s', $platform instanceof AbstractMySQLPlatform ? 'TABLE' : '', $table))->free();
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private static function measured(string $what, \Closure $work): mixed
    {
        $start = microtime(true);
        $result = $work();
        fwrite(\STDERR, \sprintf("\n%-70s %6.1f s\n", $what, microtime(true) - $start));

        return $result;
    }
}
