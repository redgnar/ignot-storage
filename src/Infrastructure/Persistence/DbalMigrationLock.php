<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Migrations\Port\MigrationLock;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/** Belongs to the connection, and with SQLite, which has no such lock, to a file beside the database. */
final class DbalMigrationLock implements MigrationLock
{
    /** Any number, as long as nothing else in the database locks the same one. */
    private const int POSTGRESQL_CLASS = 740_196_429;

    /** MariaDB shares the names of locks between databases, and allows 64 characters. */
    private const string MARIADB_NAME = "SHA2(CONCAT(DATABASE(), '.migration.', ?), 256)";

    /** @var array<string, resource> by the names of the types */
    private array $files = [];

    public function __construct(private readonly Connection $connection) {}

    public function take(TypeName $type): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof PostgreSQLPlatform => $this->connection->fetchOne(\sprintf('SELECT pg_try_advisory_lock(%d, hashtext(?))', self::POSTGRESQL_CLASS), [$type->value]) === true,
            $platform instanceof AbstractMySQLPlatform => \in_array($this->connection->fetchOne(\sprintf('SELECT GET_LOCK(%s, 0)', self::MARIADB_NAME), [$type->value]), [1, '1'], true),
            default => $this->takeFile($type),
        };
    }

    public function release(TypeName $type): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->fetchOne(\sprintf('SELECT pg_advisory_unlock(%d, hashtext(?))', self::POSTGRESQL_CLASS), [$type->value]);
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->fetchOne(\sprintf('SELECT RELEASE_LOCK(%s)', self::MARIADB_NAME), [$type->value]);
        } else {
            unset($this->files[$type->value]);
        }
    }

    private function takeFile(TypeName $type): bool
    {
        /** @var array{file: string|null}|false $database */
        $database = $this->connection->fetchAssociative('PRAGMA database_list');

        // Nobody else can open a database in the memory.
        if ($database === false || ($database['file'] ?? '') === '') {
            return true;
        }

        $file = fopen(\sprintf('%s-migration-%s', $database['file'], $type->value), 'c');

        if ($file === false) {
            throw new \RuntimeException('The directory of the database cannot be written to.');
        }

        if (!flock($file, \LOCK_EX | \LOCK_NB)) {
            return false;
        }

        $this->files[$type->value] = $file;

        return true;
    }
}
