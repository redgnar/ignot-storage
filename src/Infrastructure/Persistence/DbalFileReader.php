<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Files\Port\FileReader;
use App\Application\Objects\LocatedField;
use App\Application\Objects\ObjectQuery;
use App\Application\Objects\Port\ObjectReader;
use App\Domain\Files\FileId;
use App\Domain\Files\FileState;
use App\Domain\Files\ObjectFiles;
use App\Domain\Files\StoredFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;

/** @phpstan-import-type Row from FileRow */
final readonly class DbalFileReader implements FileReader
{
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private ObjectReader $objects, private TypeRepository $types) {}

    public function find(VisibleType $type, FileId $id): ?StoredFile
    {
        $select = $this->connection->createQueryBuilder()->select('f.*')->from(TypeTableNames::files($type->type->definition->name), 'f');
        $select->where('f.id = ' . $select->createNamedParameter($id->value));
        /** @var Row|false $row */
        $row = $this->compiler->within($select, $type, 'f.object_id')->fetchAssociative();

        $file = $row === false ? null : FileRow::read($row);

        // It has the name its field had then, and another one may have that name now.
        if ($file === null || $file->state === FileState::Left) {
            return null;
        }

        $field = LocatedField::find($type->type->definition->fields, $file->field->value);

        if ($file->object === null || $file->isRemoved() || !$type->type->definition->versioned) {
            return $field instanceof LocatedField ? $file : null;
        }

        return ($field instanceof LocatedField && $this->isNamedNow($type, $file, $file->object, $field)) || $this->isNamedOnce($type, $file, $file->object) ? $file : null;
    }

    private function isNamedNow(VisibleType $type, StoredFile $file, ObjectId $object, LocatedField $field): bool
    {
        $fields = new Fields($field->part ?? $field->field);

        return self::names($fields, $this->objects->read(ObjectQuery::one($type, $object, $fields))->last()?->content, $file);
    }

    /** Whether a revision names it, as somebody sees it. */
    private function isNamedOnce(VisibleType $type, StoredFile $file, ObjectId $object): bool
    {
        $name = $type->type->definition->name;
        $rows = [];

        foreach ([TypeTableNames::revisions($name), ...TypeTableNames::hasMigrated($type->type->definition, $type->type->version->major) ? [TypeTableNames::migrated($name)] : []] as $table) {
            /** @var list<array{type_major: int|numeric-string, type_minor: int|numeric-string, content: string}> $found */
            $found = $this->connection->fetchAllAssociative(
                \sprintf('SELECT r.type_major, r.type_minor, r.content FROM %1$s r JOIN (SELECT MAX(rev) AS rev FROM %1$s WHERE object_id = ? AND content LIKE ? GROUP BY type_major, type_minor) n ON n.rev = r.rev WHERE r.object_id = ?', $table),
                [$object->value, '%"' . $file->id->value . '"%', $object->value],
            );
            array_push($rows, ...$found);
        }

        $seen = new SeenVersions($this->types, $type);

        foreach ($rows as $row) {
            $fields = $seen->of(new TypeVersion(new MajorVersion((int) $row['type_major']), new MinorVersion((int) $row['type_minor'])));

            if ($fields !== null && self::names($fields, ObjectContentParser::shown($fields, $row['content']), $file)) {
                return true;
            }
        }

        return false;
    }

    private static function names(Fields $fields, ?ObjectContent $content, StoredFile $file): bool
    {
        return $content !== null && array_any(iterator_to_array(ObjectFiles::in($fields, $content)->ids(), false), static fn(FileId $id): bool => $id->value === $file->id->value);
    }

    public function page(Type $type, ?FileId $after, int $limit): StoredFiles
    {
        $query = $this->connection->createQueryBuilder()->select('*')->from(TypeTableNames::files($type->definition->name))->orderBy('id')->setMaxResults($limit);

        if ($after !== null) {
            $query->where('id > ' . $query->createNamedParameter($after->value));
        }

        /** @var list<Row> $rows */
        $rows = $query->fetchAllAssociative();

        return new StoredFiles(...array_map(FileRow::read(...), $rows));
    }
}
