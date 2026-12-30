<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\StructureValue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class DbalObjectReader implements ObjectReader
{
    private const array TIMED_OUT = ['57014', '70100'];

    /** @param int $seconds the longest a page may take, where the database can be told */
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private int $seconds = 5) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        if ($query->id !== null) {
            return $this->views($query);
        }

        try {
            return $this->connection->transactional(fn(): ObjectViews => $this->views($query, microtime(true) + $this->seconds));
        } catch (DriverException $exception) {
            throw \in_array($exception->getSQLState(), self::TIMED_OUT, true) ? new ReadInterrupted($exception) : $exception;
        }
    }

    /** @param float|null $until when to give up */
    private function views(ObjectQuery $query, ?float $until = null): ObjectViews
    {
        $views = [];

        foreach ($this->compiler->compile($query) as $part) {
            /** @var list<array{id: string, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string, ...<string, string|int|float|bool|null>}> $rows */
            $rows = $this->connection->fetchAllAssociative(
                ($until === null ? '' : $this->limit($until)) . $part->setMaxResults($query->size->value + 1 - \count($views))->getSQL(),
                $part->getParameters(),
                $part->getParameterTypes(),
            );

            foreach ($rows as $row) {
                $registry = RegistryRow::read($row);
                $views[] = new ObjectView(
                    new ObjectId($row['id']),
                    $registry->revision,
                    $registry->created,
                    $registry->changed,
                    $query->fields,
                    new ObjectContent($query->fields, ...self::values($query->fields, $row, 'f')),
                );
            }

            if (\count($views) > $query->size->value) {
                break;
            }
        }

        return new ObjectViews(...$views);
    }

    /** @return string what the statement has to begin with */
    private function limit(float $until): string
    {
        $platform = $this->connection->getDatabasePlatform();
        // Zero would be no limit at all.
        $milliseconds = max(1, (int) (($until - microtime(true)) * 1000));

        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(\sprintf('SET LOCAL statement_timeout = %d', $milliseconds));
        }

        return $platform instanceof MariaDBPlatform ? \sprintf('SET STATEMENT max_statement_time = %.3F FOR ', $milliseconds / 1000) : '';
    }

    /**
     * @param array<string, string|int|float|bool|null> $row
     *
     * @return list<NamedValue>
     */
    private static function values(Fields $fields, array $row, string $prefix): array
    {
        $values = [];

        foreach ($fields as $index => $field) {
            if ($field instanceof SimpleField && $row[$prefix . $index] !== null) {
                $values[] = new NamedValue($field->name, StoredValue::read($field, $row[$prefix . $index]));
            } elseif ($field instanceof StructureField) {
                $inner = self::values($field->fields, $row, $prefix . $index . '_');

                if ($inner !== []) {
                    $values[] = new NamedValue($field->name, new StructureValue(new FieldValues($field->fields, ...$inner)));
                }
            }
        }

        return $values;
    }
}
