<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\RevisionReader;
use App\Application\Objects\RevisionSummaries;
use App\Application\Objects\RevisionSummary;
use App\Application\PageSize;
use App\Domain\Objects\Exception\ObjectNotValid;
use App\Domain\Objects\ObjectContent;
use App\Domain\Objects\ObjectContentParser;
use App\Domain\Objects\ObjectId;
use App\Domain\Objects\ObjectRevision;
use App\Domain\Objects\RevisionNumber;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\Type;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;

final readonly class DbalRevisionReader implements RevisionReader
{
    public function __construct(private Connection $connection, private TypeRepository $types) {}

    public function find(Type $type, ObjectId $id, RevisionNumber $number): ?ObjectRevision
    {
        /** @var array{type_major: int|numeric-string, type_minor: int|numeric-string, content: string|null, created_at: string, created_by: string, restored_rev: int|numeric-string|null}|false $row */
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT type_major, type_minor, content, created_at, created_by, restored_rev FROM %s WHERE object_id = ? AND rev = ?', TypeTableNames::revisions($type->definition->name)),
            [$id->value, $number->value],
        );

        return $row === false ? null : new ObjectRevision(
            $number,
            $row['content'] === null ? null : $this->content($type, new TypeVersion(new MajorVersion((int) $row['type_major']), new MinorVersion((int) $row['type_minor'])), $row['content']),
            RegistryRow::authorship($row['created_by'], $row['created_at']),
            self::number($row['restored_rev']),
        );
    }

    public function list(Type $type, ObjectId $id, PageSize $size, ?RevisionNumber $before): RevisionSummaries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('rev', 'created_at', 'created_by', 'restored_rev', 'CASE WHEN content IS NULL THEN 0 ELSE 1 END AS has_content')
            ->from(TypeTableNames::revisions($type->definition->name))
            ->where('object_id = :id')
            ->setParameter('id', $id->value)
            ->orderBy('rev', 'DESC')
            ->setMaxResults($size->value + 1);

        if ($before !== null) {
            $query->andWhere('rev < :before')->setParameter('before', $before->value);
        }

        /** @var list<array{rev: int|numeric-string, created_at: string, created_by: string, restored_rev: int|numeric-string|null, has_content: int|numeric-string}> $rows */
        $rows = $query->fetchAllAssociative();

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

    private function content(Type $type, TypeVersion $version, string $json): ObjectContent
    {
        try {
            return ObjectContentParser::parse($this->types->definitionIn($type, $version)->fields, $json);
        } catch (ObjectNotValid $exception) {
            throw new \LogicException(\sprintf('A stored revision of the type "%s" is not valid.', $type->definition->name->value), previous: $exception);
        }
    }
}
