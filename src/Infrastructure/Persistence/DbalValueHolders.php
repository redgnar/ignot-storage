<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\ValueHolders;
use App\Application\Objects\TakenValue;
use App\Application\Objects\TakenValues;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\FieldName;
use App\Domain\Types\Type;
use App\Domain\Types\UniqueFields;
use App\Domain\Types\Value\SimpleValue;
use Doctrine\DBAL\Connection;

final readonly class DbalValueHolders implements ValueHolders
{
    public function __construct(private Connection $connection) {}

    public function of(Type $type, ObjectId $id, ObjectContent $content): TakenValues
    {
        return new TakenValues(...$this->taken($type, $id, $content, $type->definition->unique, false));
    }

    /** Also by an index the definition does not know: a change of the type builds one before it, and drops one after it. */
    public function byIndexes(Type $type, ObjectId $id, ObjectContent $content): TakenValues
    {
        $others = [];

        foreach (new PresentIndexes($this->connection)->of(self::table($type)) as $name => [$columns]) {
            $fields = TypeTableNames::isUnique($name) ? new UniqueFields(...array_map(static fn(string $column): FieldName => new FieldName($column), explode(',', $columns))) : null;

            if ($fields !== null && !array_any(iterator_to_array($type->definition->unique), $fields->mean(...))) {
                $others[] = $fields;
            }
        }

        return new TakenValues(...$this->taken($type, $id, $content, $type->definition->unique, false), ...$this->taken($type, $id, $content, $others, true));
    }

    /**
     * @param iterable<UniqueFields> $rules
     *
     * @return list<TakenValue>
     */
    private function taken(Type $type, ObjectId $id, ObjectContent $content, iterable $rules, bool $areOfAnotherDefinition): array
    {
        $taken = [];

        foreach ($rules as $fields) {
            $holder = $this->holder($type, $id, $content, $fields);

            if ($holder !== null) {
                $taken[] = new TakenValue($fields, $holder, $areOfAnotherDefinition);
            }
        }

        return $taken;
    }

    private function holder(Type $type, ObjectId $id, ObjectContent $content, UniqueFields $fields): ?ObjectId
    {
        $select = $this->connection->createQueryBuilder()->select('id')->from(self::table($type))->setMaxResults(1);
        $select->where('id <> ' . $select->createNamedParameter($id->value));

        foreach ($fields as $name) {
            $value = $content->valueOf($name);

            if (!$value instanceof SimpleValue) {
                return null;
            }

            $stored = StoredValue::of($value);
            $select->andWhere(\sprintf('%s = %s', $this->connection->quoteSingleIdentifier($name->value), $select->createNamedParameter($stored, StoredValue::type($stored))));
        }

        /** @var string|false $holder */
        $holder = $select->fetchOne();

        return $holder === false ? null : new ObjectId($holder);
    }

    private static function table(Type $type): string
    {
        return TypeTableNames::data($type->definition->name, $type->version->major);
    }
}
