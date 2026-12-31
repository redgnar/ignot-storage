<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeStatistics;
use App\Application\Types\Port\TypeTables;
use App\Domain\Files\FileHash;
use App\Domain\Files\FileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\ChoiceOption;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\FieldPath;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\FileField;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\MediaType;
use App\Domain\Types\Field\ReferenceField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;

final readonly class DbalTypeTables implements TypeTables, TypeStatistics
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
        foreach ($this->existing($type, $major) as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $this->connection->quoteSingleIdentifier($table));
        }
    }

    public function renew(Type $type): void
    {
        foreach ($this->existing($type->definition->name, $type->version->major) as $table) {
            TableStatistics::renew($this->connection, $table);
        }
    }

    /** @return list<string> the tables of a type, none before those that point at it */
    private function existing(TypeName $type, MajorVersion $major): array
    {
        $data = TypeTableNames::data($type, $major);
        $all = array_map(static fn(OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(), $this->connection->createSchemaManager()->introspectTableNames());
        // A creation that was interrupted may have been one of another definition.
        $parts = array_filter($all, static fn(string $table): bool => str_starts_with($table, $data . '_'));

        return array_values(array_intersect([...$parts, $data, TypeTableNames::files($type), TypeTableNames::changes($type), TypeTableNames::revisions($type), TypeTableNames::objects($type)], $all));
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
        $table->addColumn('deleted', 'boolean', ['default' => false]);
        $table->addColumn('erased', 'boolean', ['default' => false]);

        foreach (['created', 'updated'] as $write) {
            $table->addColumn($write . '_at', 'datetime_immutable');
            $table->addColumn($write . '_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        }

        $table->setPrimaryKey(['id']);

        if ($definition->fields->owner() !== null) {
            $table->addColumn('owner_id', 'guid');
            $table->addIndex(['owner_id', 'id'], TypeTableNames::index($objects, 1));
        }

        $changes = TypeTableNames::changes($definition->name);
        $table = $schema->createTable($changes);
        $table->addColumn('seq', 'bigint');
        $table->addColumn('object_id', 'guid');
        $table->addColumn('rev', 'integer');
        $table->addColumn('operation', 'string', ['length' => 16]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('created_by', 'string', ['length' => CallerIdentity::MAX_LENGTH, 'notnull' => false]);
        $table->addColumn('fields', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['seq']);
        $table->addIndex(['object_id', 'seq'], TypeTableNames::index($changes, 1));
        self::addReference($table, $objects);

        if ($definition->versioned) {
            self::addRevisions($schema, TypeTableNames::revisions($definition->name), $objects);
        }

        if ($definition->fields->haveFiles()) {
            self::addFiles($schema, TypeTableNames::files($definition->name), $objects);
        }

        $name = TypeTableNames::data($definition->name, $major);
        $this->addFields($schema, $name, 'id', $objects, $definition->fields);

        foreach ($definition->lookups as $lookup) {
            $columns = array_map(static fn(FieldName $field): string => self::quoted($field->value), iterator_to_array($lookup->fields(), false));
            $schema->getTable($name)->addIndex([...$columns, self::quoted('id')], TypeTableNames::lookup($name, $lookup));
        }

        foreach ($definition->fields as $field) {
            if ($field instanceof StructureField) {
                $this->addFields($schema, TypeTableNames::part($definition->name, $major, $field->name), 'parent_id', $name, $field->fields, $field->required);
            } elseif ($field instanceof ListField) {
                $this->addFields($schema, TypeTableNames::part($definition->name, $major, $field->name), 'parent_id', $name, $field->fields(), list: $field);
            }
        }

        return $schema;
    }

    /**
     * @param bool $required false when a row may be without any value
     * @param ListField|null $list whose entries the rows are
     */
    private function addFields(Schema $schema, string $name, string $key, string $parent, Fields $fields, bool $required = true, ?ListField $list = null): void
    {
        $table = $schema->createTable($name);
        $table->addColumn(self::quoted($key), 'guid');

        if ($list === null) {
            $table->setPrimaryKey([self::quoted($key)]);
        } else {
            $table->addColumn(TypeTableNames::POSITION, 'integer');
            $table->setPrimaryKey([self::quoted($key), TypeTableNames::POSITION]);
        }

        self::addReference($table, $parent, $key);
        $indexes = 0;

        foreach ($fields as $field) {
            if (!$field instanceof SimpleField) {
                continue;
            }

            [$type, $options] = $this->column($field);
            $table->addColumn(self::quoted($field->name->value), $type, ['notnull' => $required && ($field->required || $field === $list?->of)] + $options);

            if ($field->filterable) {
                // The id makes the order of a page complete.
                $table->addIndex([self::quoted($field->name->value), self::quoted($key)], TypeTableNames::index($name, ++$indexes));
            }
        }
    }

    private static function addRevisions(Schema $schema, string $name, string $objects): void
    {
        $table = $schema->createTable($name);
        $table->addColumn('object_id', 'guid');
        $table->addColumn('rev', 'integer');
        $table->addColumn('type_major', 'integer');
        $table->addColumn('type_minor', 'integer');
        $table->addColumn('content', 'text', ['notnull' => false]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('created_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        $table->addColumn('restored_rev', 'integer', ['notnull' => false]);
        $table->setPrimaryKey(['object_id', 'rev']);
        self::addReference($table, $objects);
    }

    private static function addFiles(Schema $schema, string $name, string $objects): void
    {
        $table = $schema->createTable($name);
        $table->addColumn('id', 'guid');
        $table->addColumn('field', 'string', ['length' => FieldPath::MAX_LENGTH]);
        $table->addColumn('object_id', 'guid', ['notnull' => false]);
        $table->addColumn('name', 'string', ['length' => FileName::MAX_LENGTH]);
        $table->addColumn('media_type', 'string', ['length' => MediaType::MAX_LENGTH]);
        $table->addColumn('size', 'bigint');
        $table->addColumn('sha256', 'string', ['length' => FileHash::LENGTH]);
        $table->addColumn('state', 'string', ['length' => 16]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('created_by', 'string', ['length' => CallerIdentity::MAX_LENGTH]);
        $table->addColumn('removed_at', 'datetime_immutable', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['object_id', 'id'], TypeTableNames::index($name, 1));
        $table->addIndex(['state', 'id'], TypeTableNames::index($name, 2));
        self::addReference($table, $objects);
    }

    private static function addReference(Table $table, string $parent, string $key = 'object_id'): void
    {
        $table->addForeignKeyConstraint($parent, [self::quoted($key)], [self::quoted('id')], [], TypeTableNames::foreignKey($table->getObjectName()->getUnqualifiedName()->getValue()));

        // DBAL adds an index of its own, although a longer one already begins with this column.
        foreach ($table->getIndexes() as $index) {
            if ($index->getUnquotedColumns() === [$key] && !$index->isPrimary()) {
                $table->dropIndex($index->getName());
            }
        }
    }

    /** @return array{string, array<string, mixed>} */
    private function column(SimpleField $field): array
    {
        return match (true) {
            $field instanceof TextField => $this->text($field->filterable ? $field->maxLength->value : null),
            $field instanceof ChoiceField => $this->text($field->filterable ? ChoiceOption::MAX_LENGTH : null),
            $field instanceof ExternalAddressField => $this->text(null),
            $field instanceof ReferenceField, $field instanceof FileField => ['guid', []],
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
