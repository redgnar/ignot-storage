<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\ListField;
use App\Domain\Types\Field\SimpleField;
use App\Domain\Types\Field\StructureField;
use App\Domain\Types\Field\TextField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\TypeDefinition;
use App\Domain\Types\Value\FieldValues;
use App\Domain\Types\Value\FoldedText;
use App\Domain\Types\Value\ListValue;
use App\Domain\Types\Value\NamedValue;
use App\Domain\Types\Value\SimpleValue;
use App\Domain\Types\Value\StructureValue;
use App\Domain\Types\Value\TextValue;
use Doctrine\DBAL\Connection;

/** The content of an object as rows in the tables of a version of its type. */
final readonly class ObjectRows
{
    /** SQLite takes the fewest in one statement. */
    private const int MAX_PARAMETERS = 32_000;

    /** One object has no more, and escaped it is still less than the 16 MB of a packet of MariaDB. */
    private const int MAX_BYTES = ObjectContent::MAX_BYTES;

    public function __construct(private Connection $connection) {}

    /** @return array<string, list<array<string, string|int|bool|null>>> by the tables, each after the one it points at */
    public static function of(TypeDefinition $definition, MajorVersion $major, ObjectId $id, ObjectContent $content): array
    {
        $rows = [TypeTableNames::data($definition->name, $major) => [['id' => $id->value] + self::row($definition->fields, $content->values)]];

        foreach ($definition->fields as $field) {
            if ($field instanceof StructureField) {
                $structure = $content->valueOf($field->name);
                // Without any value when the object has no such structure.
                $rows[TypeTableNames::part($definition->name, $major, $field->name)] = [['parent_id' => $id->value] + self::row($field->fields, $structure instanceof StructureValue ? $structure->values : null)];
            } elseif ($field instanceof ListField) {
                $rows[TypeTableNames::part($definition->name, $major, $field->name)] = self::entries($field, $id, $content);
            }
        }

        return $rows;
    }

    /** @param array<string, string|int|bool|null> ...$rows with the same columns */
    public function insert(string $table, array ...$rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_map($this->connection->quoteSingleIdentifier(...), array_keys($rows[0]));
        $places = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';

        foreach (self::portions($rows, max(1, intdiv(self::MAX_PARAMETERS, \count($columns)))) as $some) {
            $values = array_merge(...array_map(array_values(...), $some));
            $this->connection->executeStatement(
                \sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), implode(', ', array_fill(0, \count($some), $places))),
                $values,
                array_map(StoredValue::type(...), $values),
            );
        }
    }

    /**
     * @param array<array<string, string|int|bool|null>> $rows
     *
     * @return \Generator<int, non-empty-list<array<string, string|int|bool|null>>>
     */
    private static function portions(array $rows, int $most): \Generator
    {
        $some = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $size = array_sum(array_map(static fn(string|int|bool|null $value): int => \is_string($value) ? \strlen($value) : 0, $row));

            if ($some !== [] && (\count($some) === $most || $bytes + $size > self::MAX_BYTES)) {
                yield $some;
                $some = [];
                $bytes = 0;
            }

            $some[] = $row;
            $bytes += $size;
        }

        if ($some !== []) {
            yield $some;
        }
    }

    /** @return list<array<string, string|int|bool|null>> */
    private static function entries(ListField $field, ObjectId $id, ObjectContent $content): array
    {
        $list = $content->valueOf($field->name);
        $rows = [];

        foreach ($list instanceof ListValue ? $list->entries : [] as $position => $entry) {
            $values = $entry instanceof StructureValue ? $entry->values : new FieldValues($field->fields(), new NamedValue($field->of->name, $entry));
            $rows[] = ['parent_id' => $id->value, TypeTableNames::POSITION => $position] + self::row($field->fields(), $values);
        }

        return $rows;
    }

    /** @return array<string, string|int|bool|null> */
    private static function row(Fields $fields, ?FieldValues $values): array
    {
        $row = [];

        foreach ($fields as $field) {
            if ($field instanceof SimpleField) {
                $value = $values?->of($field->name);
                $row[$field->name->value] = StoredValue::of($value instanceof SimpleValue ? $value : null);

                if ($field instanceof TextField && $field->searchable) {
                    $row[TypeTableNames::folded($field->name)] = $value instanceof TextValue ? new FoldedText($value)->value : null;
                }
            }
        }

        return $row;
    }
}
