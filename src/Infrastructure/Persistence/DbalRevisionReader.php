<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\RevisionContent;
use App\Application\Objects\RevisionSummaries;
use App\Application\Objects\RevisionSummary;
use App\Application\Objects\SeenRevision;
use App\Application\PageSize;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;

final readonly class DbalRevisionReader implements RevisionReader
{
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private TypeRepository $types) {}

    public function find(VisibleType $type, ObjectId $id, RevisionNumber $number, RevisionContent $content = RevisionContent::AsWritten): ?SeenRevision
    {
        $name = $type->type->definition->name;
        $isMigrated = $content === RevisionContent::Migrated;
        $canBe = TypeTableNames::hasMigrated($type->type->definition, $type->type->version->major);

        if ($isMigrated && !$canBe) {
            return null;
        }

        $from = $isMigrated ? 'm' : 'r';
        $select = $this->connection->createQueryBuilder()
            ->select($from . '.type_major', $from . '.type_minor', $from . '.content', 'r.created_at', 'r.created_by', 'r.restored_rev', ($canBe ? 'm.rev' : 'NULL') . ' AS migrated_rev')
            ->from(TypeTableNames::revisions($name), 'r')
            ->where('r.object_id = :id AND r.rev = :number')
            ->setParameter('id', $id->value)
            ->setParameter('number', $number->value);

        if ($canBe) {
            $select->leftJoin('r', TypeTableNames::migrated($name), 'm', 'm.object_id = r.object_id AND m.rev = r.rev');
        }

        if ($isMigrated) {
            $select->andWhere('m.rev IS NOT NULL');
        }

        /** @var array{type_major: int|numeric-string, type_minor: int|numeric-string, content: string|null, created_at: string, created_by: string, restored_rev: int|numeric-string|null, migrated_rev: int|numeric-string|null}|false $row */
        $row = FormerColumn::mayBeGone(fn(): mixed => $this->compiler->within($select, $type, 'r.object_id')->fetchAssociative());

        if ($row === false) {
            return null;
        }

        $major = new MajorVersion((int) $row['type_major']);
        $seen = new SeenVersions($this->types, $type)->of(new TypeVersion($major, new MinorVersion((int) $row['type_minor'])));

        return new SeenRevision(new ObjectRevision(
            $number,
            $row['content'] === null ? null : self::content($type, $seen, $row['content']),
            RegistryRow::authorship($row['created_by'], $row['created_at']),
            self::number($row['restored_rev']),
        ), $major, $seen, $row['migrated_rev'] !== null);
    }

    public function lastDeletion(Type $type, ObjectId $id): ?RevisionNumber
    {
        /** @var int|numeric-string|null $number */
        $number = $this->connection->fetchOne(\sprintf('SELECT MAX(rev) FROM %s WHERE object_id = ? AND content IS NULL', TypeTableNames::revisions($type->definition->name)), [$id->value]);

        return self::number($number);
    }

    public function list(VisibleType $type, ObjectId $id, PageSize $size, ?RevisionNumber $before): RevisionSummaries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('rev', 'created_at', 'created_by', 'restored_rev', 'CASE WHEN content IS NULL THEN 0 ELSE 1 END AS has_content')
            ->from(TypeTableNames::revisions($type->type->definition->name), 'r')
            ->where('r.object_id = :id')
            ->setParameter('id', $id->value)
            ->orderBy('rev', 'DESC')
            ->setMaxResults($size->value + 1);

        if ($before !== null) {
            $query->andWhere('rev < :before')->setParameter('before', $before->value);
        }

        /** @var list<array{rev: int|numeric-string, created_at: string, created_by: string, restored_rev: int|numeric-string|null, has_content: int|numeric-string}> $rows */
        $rows = FormerColumn::mayBeGone(fn(): mixed => $this->compiler->within($query, $type, 'r.object_id')->fetchAllAssociative());

        return new RevisionSummaries(...array_map(
            static fn(array $row): RevisionSummary => new RevisionSummary(
                new RevisionNumber((int) $row['rev']),
                RegistryRow::authorship($row['created_by'], $row['created_at']),
                self::number($row['restored_rev']),
                (int) $row['has_content'] === 1,
            ),
            $rows,
        ));
    }

    /** @param int|numeric-string|null $stored */
    private static function number(int|string|null $stored): ?RevisionNumber
    {
        return $stored === null ? null : new RevisionNumber((int) $stored);
    }

    private static function content(VisibleType $type, ?Fields $seen, string $json): ObjectContent
    {
        try {
            return $seen === null ? new ObjectContent(null) : ObjectContentParser::shown($seen, $json);
        } catch (ObjectNotValid $exception) {
            throw new \LogicException(\sprintf('A stored revision of the type "%s" is not valid.', $type->type->definition->name->value), previous: $exception);
        }
    }
}
