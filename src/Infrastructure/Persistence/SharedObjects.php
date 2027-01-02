<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\FailedObject;
use App\Application\Migrations\FailedObjects;
use App\Application\Objects\TakenValue;
use App\Application\Objects\UniqueCheck;
use App\Domain\Migrations\Migration;
use App\Domain\Migrations\MigrationId;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\UniqueFields;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ingot\Error\ErrorReport;

/**
 * The copied objects of a migration that share values which are unique in the new version.
 *
 * They are looked for once, into a temporary table that goes with the connection, and nobody writes them until the migration ends.
 */
final class SharedObjects
{
    private const string FOUND = 'shared_objects';

    private ?MigrationId $of = null;

    /** Where the portion before began. It may have been recorded or not. */
    private string $from = '';

    public function __construct(private readonly Connection $connection) {}

    /** The next of them that are not among the failed ones. */
    public function next(Migration $migration, TypeDefinition $new, int $limit): FailedObjects
    {
        $rules = iterator_to_array($new->unique);

        if ($rules === []) {
            return new FailedObjects();
        }

        $rejected = TypeTableNames::rejected($new->name);

        if ($this->of?->value !== $migration->id->value || !$this->isThere()) {
            $this->drop();
            $this->connection->executeStatement(\sprintf('CREATE TEMPORARY TABLE %s AS %s', self::FOUND, new SharedValueFinder($this->connection)->objects(TypeTableNames::data($new->name, $migration->to()), $rules)));
            $this->connection->executeStatement(\sprintf('CREATE INDEX %1$s_id ON %1$s (id)', self::FOUND));

            if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                $this->connection->executeStatement('SET @shared_objects = 1');
            }

            [$this->of, $this->from] = [$migration->id, ''];
        }

        /** @var list<array<string, string|null>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT s.* FROM %s s WHERE %sNOT EXISTS (SELECT 1 FROM %s r WHERE r.object_id = s.id) ORDER BY s.id LIMIT %d', self::FOUND, $this->from === '' ? '' : 's.id >= ? AND ', $rejected, $limit),
            $this->from === '' ? [] : [$this->from],
        );

        if ($rows === []) {
            $this->drop();
        } else {
            $this->from = (string) $rows[0]['id'];
        }

        return new FailedObjects(...array_map(static fn(array $row): FailedObject => new FailedObject(new ObjectId((string) $row['id']), self::findings($row, $rules)), $rows));
    }

    /** A connection that was lost took the table with it. MariaDB lists no temporary tables, but a variable goes the same way. */
    private function isThere(): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return (bool) $this->connection->fetchOne(match (true) {
            $platform instanceof PostgreSQLPlatform => \sprintf("SELECT to_regclass('pg_temp.%s') IS NOT NULL", self::FOUND),
            $platform instanceof AbstractMySQLPlatform => 'SELECT @shared_objects IS NOT NULL',
            default => \sprintf("SELECT COUNT(*) FROM sqlite_temp_master WHERE name = '%s'", self::FOUND),
        });
    }

    private function drop(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->of = null;
        $this->connection->executeStatement(match (true) {
            $platform instanceof PostgreSQLPlatform => 'DROP TABLE IF EXISTS pg_temp.',
            $platform instanceof AbstractMySQLPlatform => 'DROP TEMPORARY TABLE IF EXISTS ',
            default => 'DROP TABLE IF EXISTS temp.',
        } . self::FOUND);
    }

    /**
     * @param array<string, string|null> $row
     * @param array<int, UniqueFields> $rules
     */
    private static function findings(array $row, array $rules): ErrorReport
    {
        $findings = [];

        foreach ($rules as $number => $fields) {
            $other = $row['o' . $number];

            if ($other !== null) {
                $findings[] = new TakenValue(new UniqueCheck($fields), new ObjectId($other))->finding();
            }
        }

        return ErrorReport::of(...$findings);
    }
}
