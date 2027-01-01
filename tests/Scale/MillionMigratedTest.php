<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Application\Objects\Exception\WriteInterrupted;
use App\Application\Objects\ListParameters;
use App\Application\PageSize;
use App\Domain\Migrations\MigrationState;
use App\Domain\Types\TypeName;
use App\Infrastructure\Persistence\TableStatistics;
use App\Tests\Application\Access\Readers;
use App\Tests\Conformance\Migrator;
use App\Tests\Conformance\ObjectsConformanceTestCase;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Component\Process\Process;

/** Prints what it measured: the times depend on the machine, so only the result and the memory are asserted. */
final class MillionMigratedTest extends ObjectsConformanceTestCase
{
    private const int OBJECTS = 1_000_000;

    public function testAMillionObjectsAreMigratedBesideOthers(): void
    {
        // GIVEN
        $unit = ['name' => 'unit', 'kind' => 'reference', 'to' => 'unit'];
        $street = self::described(['name' => 'street', 'kind' => 'text', 'max_length' => 100]);
        $town = self::described(['name' => 'town', 'kind' => 'text', 'max_length' => 50, 'filterable' => true]);
        $tags = ['name' => 'tags', 'kind' => 'list', 'of' => ['kind' => 'text', 'max_length' => 20, 'filterable' => true]];
        $this->define('unit', [['name' => 'title', 'kind' => 'text', 'max_length' => 50]]);
        $this->write($this->connection, 'unit', 1, '{"title":"One"}');
        $this->define('contract', [['name' => 'number', 'kind' => 'text', 'max_length' => 20, 'filterable' => true], ['name' => 'size', 'kind' => 'text', 'max_length' => 20], $unit, ['name' => 'place', 'kind' => 'structure', 'fields' => [$street, $town]], $tags]);
        $this->fill();
        $migrator = new Migrator($this->connection);
        $id = $migrator->start([
            'name' => 'contract', 'description' => 'A type.', 'lookups' => [['equal' => ['town'], 'sort' => 'size']],
            'fields' => array_map(self::described(...), [['name' => 'no', 'kind' => 'text', 'max_length' => 20, 'filterable' => true], ['name' => 'size', 'kind' => 'integer', 'filterable' => true], $unit, $town, ['name' => 'label', 'kind' => 'text', 'max_length' => 80], $tags]),
        ], [
            ['rename' => ['from' => 'number', 'to' => 'no']], ['cast' => ['field' => 'size', 'on_error' => 'null']], ['move' => ['from' => 'place.town', 'to' => 'town']], ['remove' => ['field' => 'place']],
            ['set' => ['field' => 'label', 'value' => 'old.number ~ " " ~ old.place.town']],
        ]);

        // WHEN
        $command = static fn(string ...$words): Process => new Process([\PHP_BINARY, '-d', 'memory_limit=128M', 'bin/console', ...$words, '--env=prod'], \dirname(__DIR__, 2), ['SHELL_VERBOSITY' => '0', 'APP_DEBUG' => '0'], timeout: 7200);
        $command('cache:clear')->mustRun();
        $process = $command('app:migrations:run');
        $process->start();
        $start = microtime(true);
        $longest = [];
        $refused = $written = $memory = 0;
        $quiet = $this->otherConnection();

        do {
            $state = new Migrator($quiet)->find('contract', $id)->state->value;
            $before = microtime(true);

            try {
                $this->write($quiet, 'unit', 1, \sprintf('{"title":"%d"}', ++$written));
            } catch (WriteInterrupted) {
                ++$refused;
            }

            $between = microtime(true);
            $this->listObjects(self::reader($quiet))(Readers::ofAll('contract', 'unit'), new TypeName('contract'), new ListParameters('', '', '', '', new PageSize(50)));
            $longest[$state] = [$longest[$state][0] ?? $before - $start, max($longest[$state][1] ?? 0, $between - $before), max($longest[$state][2] ?? 0, microtime(true) - $between)];
            preg_match('/^VmHWM:\s+(\d+)/m', (string) @file_get_contents(\sprintf('/proc/%d/status', $process->getPid() ?? 0)), $used);
            $memory = max($memory, (int) ($used[1] ?? 0));
            usleep(20_000);
        } while ($process->isRunning());

        // THEN
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        fwrite(\STDERR, \sprintf("\n%s\nin %.1f s and %d MB, %d writes of the other type beside it, %d refused\n", $process->getOutput(), microtime(true) - $start, intdiv($memory, 1024), $written, $refused));

        foreach ($longest as $state => [$since, $write, $read]) {
            fwrite(\STDERR, \sprintf("%-10s from %6.1f s, the longest write %6.0f ms, the longest read %6.0f ms\n", $state, $since, $write * 1000, $read * 1000));
        }

        $job = $migrator->find('contract', $id);
        self::assertSame([MigrationState::Switched, self::OBJECTS, self::OBJECTS, ['size' => self::OBJECTS / 1000]], [$job->state, $job->total, $job->copied, iterator_to_array($job->emptied)]);
        self::assertEquals([self::OBJECTS, 2 * self::OBJECTS], [$this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_v2'), $this->connection->fetchOne('SELECT COUNT(*) FROM data_contract_v2_tags')]);
        $quiet->close();
    }

    private function fill(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::OBJECTS));
        }

        // Twelve digits, as many as the last part of an id has.
        $id = $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", 'CAST(100000000000 + n AS CHAR(12))');
        $id = \sprintf('CAST(%s AS %s)', $id, $platform->getGuidTypeDeclarationSQL([]));
        $unit = \sprintf("CAST('%s' AS %s)", self::id(1), $platform->getGuidTypeDeclarationSQL([]));
        $number = 'CAST(100000 + n % 20000 AS CHAR(6))';

        foreach ([
            'data_contract_objects (id, rev, created_at, created_by, updated_at, updated_by)' => "$id, 1, '2026-12-29 11:00:00', 'somebody', '2026-12-29 11:00:00', 'somebody'",
            'data_contract_v1 (id, number, size, unit)' => "$id, $number, CASE WHEN n % 1000 = 0 THEN 'large' ELSE $number END, $unit",
            'data_contract_v1_place (parent_id, street, town)' => "$id, 'A street 1', " . $platform->getConcatExpression("'town '", $number),
            'data_contract_v1_tags (parent_id, _position, value)' => "$id, 0, 'first'",
            'data_contract_v1_tags (parent_id, value, _position)' => "$id, $number, 1",
        ] as $table => $values) {
            $this->connection->executeStatement(\sprintf('INSERT INTO %s WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d) SELECT %s FROM numbers', $table, self::OBJECTS, $values));
        }

        foreach (['objects', 'v1', 'v1_place', 'v1_tags'] as $table) {
            TableStatistics::renew($this->connection, 'data_contract_' . $table);
        }
    }
}
