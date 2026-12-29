<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Exception\ReadInterrupted;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\NamedValue;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;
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
            return $this->connection->transactional(function () use ($query): ObjectViews {
                if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    $this->connection->executeStatement(\sprintf("SET LOCAL statement_timeout = '%ds'", $this->seconds));
                }

                return $this->views($query);
            });
        } catch (DriverException $exception) {
            throw \in_array($exception->getSQLState(), self::TIMED_OUT, true) ? new ReadInterrupted($exception) : $exception;
        }
    }

    private function views(ObjectQuery $query): ObjectViews
    {
        $limited = $query->id === null && $this->connection->getDatabasePlatform() instanceof MariaDBPlatform
            ? \sprintf('SET STATEMENT max_statement_time = %d FOR ', $this->seconds)
            : '';
        $views = [];

        foreach ($this->compiler->compile($query) as $part) {
            /** @var list<array{id: string, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string, ...<string, string|int|float|bool|null>}> $rows */
            $rows = $this->connection->fetchAllAssociative(
                $limited . $part->setMaxResults($query->size->value + 1 - \count($views))->getSQL(),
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
                    self::content($query->fields, $row),
                );
            }

            if (\count($views) > $query->size->value) {
                break;
            }
        }

        return new ObjectViews(...$views);
    }

    /** @param array<string, string|int|float|bool|null> $row */
    private static function content(Fields $fields, array $row): ObjectContent
    {
        $values = [];

        foreach ($fields as $index => $field) {
            $stored = $row['f' . $index];

            if ($stored !== null) {
                $values[] = new NamedValue($field->name, StoredValue::read($field, $stored));
            }
        }

        return new ObjectContent($fields, ...$values);
    }
}
