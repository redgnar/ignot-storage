<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeStatistics;
use App\Application\Types\Port\TypeTables;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

final readonly class DbalTypeTables implements TypeTables, TypeStatistics
{
    private TypeSchema $schema;

    public function __construct(private Connection $connection)
    {
        $this->schema = new TypeSchema($connection);
    }

    public function create(TypeDefinition $definition, MajorVersion $major): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $statements = $this->schema->of($definition, $major)->toSql($platform);

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->execute($statements);

            return;
        }

        $this->connection->transactional(fn() => $this->execute($statements));
    }

    public function drop(TypeName $type, MajorVersion $major): void
    {
        foreach ($this->schema->present($type, $major) as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $this->connection->quoteSingleIdentifier($table));
        }
    }

    public function renew(Type $type): void
    {
        foreach ($this->schema->present($type->definition->name, $type->version->major) as $table) {
            TableStatistics::renew($this->connection, $table);
        }
    }

    /** @param list<string> $statements */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }
}
