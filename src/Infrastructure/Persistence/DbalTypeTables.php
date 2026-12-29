<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeTables;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;

final readonly class DbalTypeTables implements TypeTables
{
    /** MariaDB keeps a shorter varchar on the page of its row, where too many of them do not fit. */
    private const int SHORTEST_VARCHAR = 64;

    public function __construct(private Connection $connection) {}

    public function create(TypeDefinition $definition, MajorVersion $major): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $statements = $this->schema($definition, $major)->toSql($platform);

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->execute($statements);

            return;
        }

        $this->connection->transactional(fn() => $this->execute($statements));
    }

    public function drop(TypeName $type, MajorVersion $major): void
    {
        foreach ([TypeTableNames::data($type, $major), TypeTableNames::changes($type), TypeTableNames::revisions($type), TypeTableNames::audit($type), TypeTableNames::objects($type)] as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $this->connection->quoteSingleIdentifier($table));
        }
    }

    /** @param list<string> $statements */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function schema(TypeDefinition $definition, MajorVersion $major): Schema
    {
        $schema = new Schema([], [], $this->connection->createSchemaManager()->createSchemaConfig());
        $objects = TypeTableNames::objects($definition->name);
        $table = $schema->createTable($objects);
        $table->addColumn('id', 'guid');
        $table->addColumn('rev', 'integer');

        foreach (['created', 'updated'] as $write) {
            $table->addColumn($write . '_at', 'datetime_immutable');
            $table->addColumn($write . '_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        }

        $table->setPrimaryKey(['id']);

        $changes = TypeTableNames::changes($definition->name);
        $table = $schema->createTable($changes);
        $table->addColumn('seq', 'bigint');
        $table->addColumn('object_id', 'guid');
        $table->addColumn('operation', 'string', ['length' => 16]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->setPrimaryKey(['seq']);
        // Without an index on exactly the columns of the key, DBAL adds one named by a short hash.
        $table->addIndex(['object_id'], $changes . '_object_idx');
        $table->addForeignKeyConstraint($objects, ['object_id'], ['id'], [], $changes . '_fk');

        if ($definition->versioned) {
            self::addRevisions($schema, TypeTableNames::revisions($definition->name), $objects);
        }

        if ($definition->audited) {
            self::addAudit($schema, TypeTableNames::audit($definition->name), $objects);
        }

        $name = TypeTableNames::data($definition->name, $major);
        $table = $schema->createTable($name);
        $table->addColumn(self::quoted('id'), 'guid');
        $table->setPrimaryKey([self::quoted('id')]);
        $table->addForeignKeyConstraint($objects, [self::quoted('id')], ['id'], [], $name . '_fk');

        foreach ($definition->fields as $field) {
            [$type, $options] = $this->column($field);
            $table->addColumn(self::quoted($field->name->value), $type, ['notnull' => $field->required] + $options);

            if ($field->filterable) {
                // The id makes the order of a page complete.
                $table->addIndex([self::quoted($field->name->value), self::quoted('id')], \sprintf('%s_%s_idx', $name, $field->name->value));
            }
        }

        return $schema;
    }

    private static function addRevisions(Schema $schema, string $name, string $objects): void
    {
        $table = $schema->createTable($name);
        $table->addColumn('object_id', 'guid');
        $table->addColumn('rev', 'integer');
        $table->addColumn('type_major', 'integer');
        $table->addColumn('type_minor', 'integer');
        $table->addColumn('content', 'text');
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('created_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        $table->addColumn('restored_rev', 'integer', ['notnull' => false]);
        $table->setPrimaryKey(['object_id', 'rev']);
        self::addReference($table, $objects, $name . '_fk');
    }

    private static function addReference(Table $table, string $objects, string $name): void
    {
        $table->addForeignKeyConstraint($objects, ['object_id'], ['id'], [], $name);

        // DBAL adds an index of its own, although a longer one already begins with this column.
        foreach ($table->getIndexes() as $index) {
            if ($index->getColumns() === ['object_id']) {
                $table->dropIndex($index->getName());
            }
        }
    }

    private static function addAudit(Schema $schema, string $name, string $objects): void
    {
        $table = $schema->createTable($name);
        $table->addColumn('seq', 'bigint');
        $table->addColumn('object_id', 'guid');
        $table->addColumn('rev', 'integer');
        $table->addColumn('operation', 'string', ['length' => 16]);
        $table->addColumn('fields', 'text');
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('created_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        $table->setPrimaryKey(['seq']);
        $table->addIndex(['object_id', 'seq'], $name . '_object_idx');
        $table->addForeignKeyConstraint($objects, ['object_id'], ['id'], [], $name . '_fk');
    }

    /** @return array{string, array<string, mixed>} */
    private function column(Field $field): array
    {
        return match (true) {
            $field instanceof TextField => $this->text($field->filterable ? $field->maxLength->value : null),
            $field instanceof ChoiceField => $this->text($field->filterable ? ChoiceOption::MAX_LENGTH : null),
            $field instanceof ExternalAddressField => $this->text(null),
            $field instanceof IntegerField => ['bigint', []],
            $field instanceof DecimalField => ['decimal', ['precision' => $field->precision->value, 'scale' => $field->scale->value]],
            $field instanceof DateField => ['date_immutable', []],
            $field instanceof DateTimeField => ['datetime_immutable', []],
            $field instanceof BooleanField => ['boolean', []],
            default => throw new \LogicException(\sprintf('No column for a field of class %s.', $field::class)),
        };
    }

    /** @return array{string, array<string, mixed>} */
    private function text(?int $length): array
    {
        $options = $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? ['platformOptions' => ['collation' => 'C']]
            : [];

        return $length === null
            ? ['text', $options]
            : ['string', ['length' => max(self::SHORTEST_VARCHAR, $length)] + $options];
    }

    /** Without quotes, a name that is a word of SQL is quoted only when DBAL knows the word. */
    private static function quoted(string $name): string
    {
        return '`' . $name . '`';
    }
}
