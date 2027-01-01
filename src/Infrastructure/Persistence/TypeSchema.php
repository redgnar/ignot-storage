<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\LocatedField;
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
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;

/** What the tables of a type look like. */
final readonly class TypeSchema
{
    /** MariaDB keeps a shorter varchar on the page of its row, where too many of them do not fit. */
    private const int SHORTEST_VARCHAR = 64;

    public function __construct(private Connection $connection) {}

    /** @param bool $keepsFiles whether there are files, although no field is for them */
    public function of(TypeDefinition $definition, MajorVersion $major, bool $keepsFiles = false): Schema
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
            $owner = TypeTableNames::owner($major);
            // Whoever writes objects after a migration does not know the column of the version before.
            $table->addColumn($owner, 'guid', ['notnull' => false]);
            $table->addIndex([$owner, 'id'], TypeTableNames::index($objects, 1));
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

        $deletions = TypeTableNames::deletions($definition->name);
        $table = $schema->createTable($deletions);
        $table->addColumn('object_id', 'guid');
        $table->addColumn('rev', 'integer');
        $table->addColumn('deletion_id', 'guid');
        $table->addColumn('owner_type', 'string', ['length' => TypeName::MAX_LENGTH, 'notnull' => false]);
        $table->addColumn('owner_id', 'guid', ['notnull' => false]);
        // Of all objects that the deletion changed. Who only lost a reference has none here.
        $table->addColumn('types', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['object_id', 'rev', 'deletion_id']);
        $table->addIndex(['deletion_id', 'object_id'], TypeTableNames::index($deletions, 1));
        self::addReference($table, $objects);

        if ($definition->versioned) {
            self::addRevisions($schema, TypeTableNames::revisions($definition->name), $objects);
        }

        if (TypeTableNames::hasMigrated($definition, $major)) {
            $table = $schema->createTable(TypeTableNames::migrated($definition->name));
            $table->addColumn('object_id', 'guid');
            $table->addColumn('rev', 'integer');
            $table->addColumn('type_major', 'integer');
            $table->addColumn('type_minor', 'integer');
            $table->addColumn('content', 'text');
            $table->setPrimaryKey(['object_id', 'rev']);
            self::addReference($table, $objects);
        }

        if (TypeTableNames::hasOwners($major)) {
            $owners = TypeTableNames::owners($definition->name);
            $table = $schema->createTable($owners);
            $table->addColumn('object_id', 'guid');
            $table->addColumn('owner_type', 'string', ['length' => TypeName::MAX_LENGTH]);
            $table->addColumn('owner_id', 'guid');
            $table->setPrimaryKey(['object_id']);
            $table->addIndex(['owner_id', 'object_id'], TypeTableNames::index($owners, 1));
            self::addReference($table, $objects);
        }

        if ($keepsFiles || $definition->fields->haveFiles()) {
            self::addFiles($schema, TypeTableNames::files($definition->name), $objects);
        }

        $name = TypeTableNames::data($definition->name, $major);
        $this->addFields($schema, $name, 'id', $objects, $definition->fields);

        foreach ($definition->lookups as $lookup) {
            $columns = array_map(static fn(FieldName $field): string => self::quoted($field->value), iterator_to_array($lookup->fields(), false));
            $schema->getTable($name)->addIndex([...$columns, self::quoted('id')], TypeTableNames::lookup($name, $lookup));
        }

        foreach ($definition->unique as $fields) {
            $columns = array_map(static fn(FieldName $field): string => self::quoted($field->value), iterator_to_array($fields, false));
            \assert($columns !== []);
            $schema->getTable($name)->addUniqueIndex($columns, TypeTableNames::unique($name, $fields));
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

    /** @return array<string, array<string, int>> in characters, by table and column */
    public static function longestTexts(TypeDefinition $definition, MajorVersion $major): array
    {
        $longest = [];

        foreach (LocatedField::all($definition->fields) as $located) {
            $longest[self::tableOf($located, $definition, $major)][$located->field->name->value] = $located->field->characters();
        }

        return $longest;
    }

    /** @return array<string, list<FieldName>> the searchable fields by their tables */
    public static function searchable(TypeDefinition $definition, MajorVersion $major): array
    {
        $fields = [];

        foreach (LocatedField::all($definition->fields) as $located) {
            if ($located->field instanceof TextField && $located->field->searchable) {
                $fields[self::tableOf($located, $definition, $major)][] = $located->field->name;
            }
        }

        return $fields;
    }

    private static function tableOf(LocatedField $located, TypeDefinition $definition, MajorVersion $major): string
    {
        return $located->part === null
            ? TypeTableNames::data($definition->name, $major)
            : TypeTableNames::part($definition->name, $major, $located->part->name);
    }

    /** @return list<string> without its indexes, and without foreign keys where they can be added later */
    public function bare(Table $table): array
    {
        $platform = $this->connection->getDatabasePlatform();
        $bare = $table->edit()->setIndexes();

        return $platform->getCreateTableSQL(($platform instanceof SQLitePlatform ? $bare : $bare->setForeignKeyConstraints())->create());
    }

    /** @return list<string> the tables of a type, none before those that point at it */
    public function present(TypeName $type, MajorVersion $major): array
    {
        $data = TypeTableNames::data($type, $major);
        $all = array_map(static fn(OptionallyQualifiedName $name): string => $name->getUnqualifiedName()->getValue(), $this->connection->createSchemaManager()->introspectTableNames());
        // A creation that was interrupted may have been one of another definition.
        $parts = array_filter($all, static fn(string $table): bool => str_starts_with($table, $data . '_'));

        return array_values(array_intersect([...$parts, $data, TypeTableNames::files($type), TypeTableNames::changes($type), TypeTableNames::deletions($type), TypeTableNames::migrated($type), TypeTableNames::owners($type), TypeTableNames::revisions($type), TypeTableNames::objects($type)], $all));
    }

    /** @return array<string, string> the tables with the content of every other version, none before those that point at it, and the column with the id of the object */
    public function ofOtherVersions(TypeName $type, MajorVersion $major): array
    {
        $data = $parts = [];

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $name) {
            $table = $name->getUnqualifiedName()->getValue();
            [$of, $version] = TypeTableNames::parse($table) ?? ['', ''];

            if ($of !== $type->value || \in_array($version, [(string) $major->value, ...TypeTableNames::SHARED], true)) {
                continue;
            }

            if ($table === TypeTableNames::data($type, new MajorVersion((int) $version))) {
                $data[$table] = 'id';
            } else {
                $parts[$table] = 'parent_id';
            }
        }

        return $parts + $data;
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

            if ($field instanceof TextField && $field->searchable) {
                [$type, $options] = $this->text(null);
                $table->addColumn(self::quoted(TypeTableNames::folded($field->name)), $type, ['notnull' => false] + $options);
            }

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
