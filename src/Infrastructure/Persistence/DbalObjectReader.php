<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\ObjectQuery;
use App\Application\Objects\ObjectView;
use App\Application\Objects\ObjectViews;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Objects\NamedValue;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;

final readonly class DbalObjectReader implements ObjectReader
{
    public function __construct(private ObjectQueryCompiler $compiler) {}

    public function read(ObjectQuery $query): ObjectViews
    {
        $views = [];

        foreach ($this->compiler->compile($query) as $part) {
            /** @var list<array{id: string, rev: int|numeric-string, created_at: string, created_by: string, updated_at: string, updated_by: string, ...<string, string|int|float|bool|null>}> $rows */
            $rows = $part->setMaxResults($query->size->value + 1 - \count($views))->fetchAllAssociative();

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
