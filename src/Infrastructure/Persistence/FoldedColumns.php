<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Field\TextMaxLength;
use App\Domain\Types\Field\TextMinLength;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\TextValue;
use Doctrine\DBAL\Connection;

/** Folds the texts that were written before their field became searchable. */
final readonly class FoldedColumns
{
    /** Rows of one transaction. Whoever writes one of them waits for it. */
    private const int PORTION = 2_000;

    /** Values of one statement, which compares each row with all of them. */
    private const int AT_ONCE = 200;

    public function __construct(private Connection $connection, private ShortWaits $waits) {}

    /** Of every row that has none yet. What was folded by whoever wrote the text stays. */
    public function fill(string $table, FieldName ...$fields): void
    {
        $missing = array_map(fn(FieldName $field): string => \sprintf('(%s IS NOT NULL AND %s IS NULL)', $this->quoted($field->value), $this->quoted(TypeTableNames::folded($field))), $fields);
        $keys = $this->keys($table);
        $after = null;

        do {
            $this->waits->transaction(function () use ($table, $keys, $fields, $missing, &$after): void {
                $rows = $this->rows($table, $keys, $fields, implode(' OR ', $missing), [], $after);
                $this->write($table, $keys, $fields, $rows, false);
                $after = \count($rows) === self::PORTION ? $rows[self::PORTION - 1] : null;
            });
        } while ($after !== null);

        TableStatistics::renew($this->connection, $table);
    }

    /**
     * Of every object that was written since a change, whatever is there.
     *
     * @param string $changes the table of the changes
     */
    public function renew(string $table, string $changes, int $since, FieldName ...$fields): void
    {
        $keys = $this->keys($table);
        $after = null;

        do {
            $rows = $this->rows($table, $keys, $fields, \sprintf('%s IN (SELECT object_id FROM %s WHERE seq > ?)', $keys[0], $changes), [$since], $after);
            $this->write($table, $keys, $fields, $rows, true);
            $after = \count($rows) === self::PORTION ? $rows[self::PORTION - 1] : null;
        } while ($after !== null);
    }

    /**
     * @param non-empty-list<string> $keys
     * @param array<FieldName> $fields
     * @param list<int> $parameters
     * @param list<int|string|null>|null $after the last row of the portion before
     *
     * @return list<list<int|string|null>> the key and the texts
     */
    private function rows(string $table, array $keys, array $fields, string $condition, array $parameters, ?array $after): array
    {
        if ($after !== null) {
            // The first comparison alone is found in the index by every database.
            $condition = isset($keys[1]) ? \sprintf('(%s) AND %2$s >= ? AND (%2$s > ? OR %3$s > ?)', $condition, ...$keys) : \sprintf('(%s) AND %s > ?', $condition, $keys[0]);
            $parameters = [...$parameters, ...isset($keys[1]) ? [$after[0], $after[0], $after[1]] : [$after[0]]];
        }

        /** @var list<list<int|string|null>> $rows */
        $rows = $this->connection->fetchAllNumeric(\sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY %s LIMIT %d',
            implode(', ', [...$keys, ...array_map(fn(FieldName $field): string => $this->quoted($field->value), $fields)]),
            $table,
            $condition,
            implode(', ', $keys),
            self::PORTION,
        ), $parameters);

        return $rows;
    }

    /**
     * @param non-empty-list<string> $keys
     * @param array<FieldName> $fields
     * @param list<list<int|string|null>> $rows
     * @param bool $again whether what is there is folded again
     */
    private function write(string $table, array $keys, array $fields, array $rows, bool $again): void
    {
        $isRow = implode(' AND ', array_map(static fn(string $key): string => $key . ' = ?', $keys));

        foreach (array_chunk($rows, max(1, intdiv(self::AT_ONCE, \count($fields)))) as $some) {
            $sets = $parameters = [];

            foreach (array_values($fields) as $number => $field) {
                $folded = $this->quoted(TypeTableNames::folded($field));
                // Other entries of the same list stay as they are.
                $case = \sprintf('CASE %sELSE %s END', str_repeat(\sprintf('WHEN %s THEN ? ', $isRow), \count($some)), $folded);
                $sets[] = \sprintf($again ? '%s = %s' : '%1$s = COALESCE(%1$s, %2$s)', $folded, $case);

                foreach ($some as $row) {
                    array_push($parameters, ...\array_slice($row, 0, \count($keys)));
                    $parameters[] = self::folded($row[\count($keys) + $number]);
                }
            }

            $ids = array_values(array_unique(array_column($some, 0)));
            $this->connection->executeStatement(
                \sprintf('UPDATE %s SET %s WHERE %s IN (%s)', $table, implode(', ', $sets), $keys[0], implode(', ', array_fill(0, \count($ids), '?'))),
                [...$parameters, ...$ids],
            );
        }
    }

    private static function folded(int|string|null $text): ?string
    {
        return $text === null ? null : new FoldedText(new TextValue((string) $text, new TextMinLength(), new TextMaxLength()))->value;
    }

    /** @return non-empty-list<string> */
    private function keys(string $table): array
    {
        $columns = $this->connection->createSchemaManager()->introspectTable($table)->getPrimaryKey()?->getUnquotedColumns() ?? [];

        return $columns === [] ? throw new \LogicException(\sprintf('The table "%s" has no key.', $table)) : array_map($this->quoted(...), $columns);
    }

    private function quoted(string $name): string
    {
        return $this->connection->quoteSingleIdentifier($name);
    }
}
