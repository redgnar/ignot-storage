<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * Many write objects of a type at once, and nobody does while its definition is switched.
 * Both hold until the transaction ends. SQLite has one writer anyway.
 */
final readonly class TypeGate
{
    /** Any number, as long as nothing else in the database locks the same one. */
    private const int POSTGRESQL_CLASS = 740_196_428;

    public function __construct(private Connection $connection) {}

    public function enter(TypeName $type): void
    {
        $this->lock($type, 'pg_advisory_xact_lock_shared', 'LOCK IN SHARE MODE');
    }

    /** Whoever comes later waits behind it. */
    public function close(TypeName $type): void
    {
        $this->lock($type, 'pg_advisory_xact_lock', 'FOR UPDATE');
    }

    private function lock(TypeName $type, string $function, string $clause): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            // Unlike a lock on a row, it lets nobody pass who comes after one that waits.
            $this->connection->fetchOne(\sprintf('SELECT %s(%d, hashtext(?))', $function, self::POSTGRESQL_CLASS), [$type->value]);
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            // The row of the first version is always there. That of the type is written by every write to its objects.
            $id = $this->connection->fetchOne('SELECT id FROM types WHERE name = ?', [$type->value]);
            $this->connection->fetchOne('SELECT major FROM type_versions WHERE type_id = ? AND major = 1 AND minor = 0 ' . $clause, [$id === false ? null : $id]);
        }
    }
}
