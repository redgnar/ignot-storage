<?php

declare(strict_types=1);

namespace App\Tests\Scale;

use App\Application\Access\VisibleType;
use App\Application\PageSize;
use App\Domain\Objects\ChangeNumber;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\TypeDefinitionParser;
use App\Infrastructure\Persistence\DbalAuditReader;
use App\Infrastructure\Persistence\DbalChangeReader;
use App\Infrastructure\Persistence\DbalRevisionReader;
use App\Infrastructure\Persistence\DbalTypeRepository;
use App\Infrastructure\Persistence\ObjectQueryCompiler;
use App\Tests\Conformance\ObjectsConformanceTestCase;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Log\AbstractLogger;

/** A thousand objects with a thousand changes each. Prints the plans and the times, and asserts the plans. */
final class MillionChangesTest extends ObjectsConformanceTestCase
{
    private const int CHANGES = 1_000_000;

    private const int OBJECTS = 1000;

    public function testAPageOfTheHistoryIsReadThroughAnIndex(): void
    {
        // GIVEN
        $type = $this->define('sale', [['name' => 'number', 'kind' => 'integer']], versioned: true, audited: true);
        $this->fill();
        $log = new class extends AbstractLogger {
            /** @var list<array{string, array<int|string, mixed>}> */
            private array $selects = [];

            /** @return array{string, array<int|string, mixed>} the only one since it was last asked */
            public function take(): array
            {
                $selects = $this->selects;
                $this->selects = [];

                return \count($selects) === 1 ? $selects[0] : throw new \LogicException(\sprintf('%d selects.', \count($selects)));
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if (\is_string($context['sql'] ?? null) && str_starts_with($context['sql'], 'SELECT') && str_contains($context['sql'], 'data_sale')) {
                    $this->selects[] = [$context['sql'], (array) ($context['params'] ?? [])];
                }
            }
        };
        $connection = DriverManager::getConnection($this->connection->getParams(), new Configuration()->setMiddlewares([new Middleware($log)]));
        $id = new ObjectId(self::id(100_000_000_005));
        $size = new PageSize(50);
        $middle = new ChangeNumber(self::CHANGES >> 1);
        $reads = [
            'the first changes' => static fn(): object => new DbalChangeReader($connection)->list($type, $size, null),
            'changes in the middle' => static fn(): object => new DbalChangeReader($connection)->list($type, $size, $middle),
            'the newest revisions' => static fn(): object => new DbalRevisionReader($connection, new ObjectQueryCompiler($connection), new DbalTypeRepository($connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), $id, $size, null),
            'revisions in the middle' => static fn(): object => new DbalRevisionReader($connection, new ObjectQueryCompiler($connection), new DbalTypeRepository($connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), $id, $size, new RevisionNumber(500)),
            'the newest entries of the audit' => static fn(): object => new DbalAuditReader($connection, new ObjectQueryCompiler($connection), new DbalTypeRepository($connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), $id, $size, null),
            'entries in the middle' => static fn(): object => new DbalAuditReader($connection, new ObjectQueryCompiler($connection), new DbalTypeRepository($connection, new TypeDefinitionParser()))->list(VisibleType::everything($type), $id, $size, $middle),
        ];
        $unread = [];

        foreach ($reads as $name => $read) {
            // WHEN
            $start = microtime(true);
            $read();
            fwrite(\STDERR, \sprintf("\n%-35s %7.1f ms\n", $name, (microtime(true) - $start) * 1000));

            // THEN
            [$sql, $parameters] = $log->take();
            $plan = $this->plan($sql, array_values($parameters));
            fwrite(\STDERR, '    ' . str_replace("\n", "\n    ", $plan) . "\n");

            if (!$this->readsOnlyThePage($plan)) {
                $unread[] = $name;
            }
        }

        $connection->close();
        self::assertSame([], $unread);
    }

    private function fill(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET max_recursive_iterations = %d', self::CHANGES));
        }

        foreach (range(0, self::OBJECTS - 1) as $number) {
            $this->connection->insert('data_sale_objects', ['id' => self::id(100_000_000_000 + $number), 'rev' => 1, 'created_at' => '2026-12-29 11:00:00', 'created_by' => 'somebody', 'updated_at' => '2026-12-29 11:00:00', 'updated_by' => 'somebody']);
        }

        $id = \sprintf('CAST(%s AS %s)', $platform->getConcatExpression("'0195c1a2-7b3e-7f10-9c44-'", \sprintf('CAST(100000000000 + n %% %d AS CHAR(12))', self::OBJECTS)), $platform->getGuidTypeDeclarationSQL([]));
        $rev = \sprintf('(n - n %% %1$d) / %1$d + 1', self::OBJECTS);
        $moment = $platform instanceof PostgreSQLPlatform ? "CAST('2026-12-29 11:00:00' AS TIMESTAMP)" : "'2026-12-29 11:00:00'";

        foreach ([
            'data_sale_revisions (object_id, rev, type_major, type_minor, content, created_at, created_by)' => "$id, $rev, 1, 0, '{\"number\":1}', $moment, 'somebody'",
            'data_sale_changes (seq, object_id, rev, operation, fields, created_at, created_by)' => "n, $id, $rev, 'update', '[\"number\"]', $moment, 'somebody'",
        ] as $table => $values) {
            $numbers = \sprintf('WITH RECURSIVE numbers (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM numbers WHERE n < %d)', self::CHANGES);
            $this->connection->executeStatement(\sprintf('INSERT INTO %s %s SELECT %s FROM numbers', $table, $numbers, $values));
        }

        foreach ($platform instanceof SQLitePlatform ? [] : ['changes', 'revisions'] as $table) {
            $this->connection->executeQuery(\sprintf('ANALYZE %s data_sale_%s', $platform instanceof AbstractMySQLPlatform ? 'TABLE' : '', $table))->free();
        }
    }

    /** @param list<mixed> $parameters */
    private function plan(string $sql, array $parameters): string
    {
        $platform = $this->connection->getDatabasePlatform();
        $explain = match (true) {
            $platform instanceof PostgreSQLPlatform => 'EXPLAIN (COSTS OFF) ',
            $platform instanceof SQLitePlatform => 'EXPLAIN QUERY PLAN ',
            default => 'EXPLAIN ',
        };

        return implode("\n", array_map(
            static fn(array $row): string => implode(' ', array_filter($row, \is_scalar(...))),
            $this->connection->fetchAllNumeric($explain . $sql, $parameters),
        ));
    }

    /** Through an index, without sorting what was found or leaving out what belongs to other objects. */
    private function readsOnlyThePage(string $plan): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return preg_match(match (true) {
            $platform instanceof PostgreSQLPlatform => '/Index (Only )?Scan/',
            $platform instanceof SQLitePlatform => '/SEARCH .* USING .*(INDEX|PRIMARY KEY)/',
            default => '/^\S+ SIMPLE \S+ (?!ALL |index )/m',
        }, $plan) === 1 && preg_match('/Sort|Filter:|TEMP B-TREE|filesort/', $plan) === 0;
    }
}
