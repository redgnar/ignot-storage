<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeTables;
use App\Domain\Types\Field\BooleanField;
use App\Domain\Types\Field\ChoiceField;
use App\Domain\Types\Field\DateField;
use App\Domain\Types\Field\DateTimeField;
use App\Domain\Types\Field\DecimalField;
use App\Domain\Types\Field\ExternalAddressField;
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\IntegerField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\TypeDefinition;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;

final readonly class DbalTypeTables implements TypeTables
{
    /** MariaDB keeps a shorter varchar on the page of its row, where too many of them do not fit. */
    private const int SHORTEST_VARCHAR = 64;

    public function __construct(private Connection $connection) {}

    public function create(TypeDefinition $definition, int $major): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $statements = $this->schema($definition, $major)->toSql($platform);

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->execute($statements);

            return;
        }

        $this->connection->transactional(fn() => $this->execute($statements));
    }

    public function drop(string $type, int $major): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS ' . $this->connection->quoteSingleIdentifier(self::name($type, $major)));
    }

    /** @param list<string> $statements */
    private function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    private function schema(TypeDefinition $definition, int $major): Schema
    {
        $name = self::name($definition->name, $major);
        $schema = new Schema([], [], $this->connection->createSchemaManager()->createSchemaConfig());
        $table = $schema->createTable(self::quoted($name));
        $table->addColumn(self::quoted('id'), 'guid');
        $table->setPrimaryKey([self::quoted('id')]);
        $table->addForeignKeyConstraint('objects', [self::quoted('id')], ['id'], [], $name . '_fk');

        foreach ($definition->fields as $field) {
            [$type, $options] = $this->column($field);
            $table->addColumn(self::quoted($field->name), $type, ['notnull' => $field->required] + $options);

            if ($field->filterable) {
                // The id makes the order of a page complete.
                $table->addIndex([self::quoted($field->name), self::quoted('id')], \sprintf('%s_%s_idx', $name, $field->name));
            }
        }

        return $schema;
    }

    /** @return array{string, array<string, mixed>} */
    private function column(Field $field): array
    {
        return match (true) {
            $field instanceof TextField => $this->text($field->filterable ? $field->maxLength : null),
            $field instanceof ChoiceField => $this->text($field->filterable ? ChoiceField::MAX_OPTION_LENGTH : null),
            $field instanceof ExternalAddressField => $this->text(null),
            $field instanceof IntegerField => ['bigint', []],
            $field instanceof DecimalField => ['decimal', ['precision' => $field->precision, 'scale' => $field->scale]],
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

    private static function name(string $type, int $major): string
    {
        return \sprintf('data_%s_v%d', $type, $major);
    }

    /** Without quotes, a name that is a word of SQL is quoted only when DBAL knows the word. */
    private static function quoted(string $name): string
    {
        return '`' . $name . '`';
    }
}
