<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\VisibleType;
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
use App\Domain\Types\Field\Field;
use App\Domain\Types\Field\Fields;
use App\Domain\Types\Field\MaskedField;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\TypeRepository;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\Connection;

final readonly class DbalRevisionReader implements RevisionReader
{
    public function __construct(private Connection $connection, private ObjectQueryCompiler $compiler, private TypeRepository $types) {}

    public function find(VisibleType $type, ObjectId $id, RevisionNumber $number): ?ObjectRevision
    {
        $select = $this->connection->createQueryBuilder()
            ->select('r.type_major', 'r.type_minor', 'r.content', 'r.created_at', 'r.created_by', 'r.restored_rev')
            ->from(TypeTableNames::revisions($type->type->definition->name), 'r')
            ->where('r.object_id = :id AND r.rev = :number')
            ->setParameter('id', $id->value)
            ->setParameter('number', $number->value);
        /** @var array{type_major: int|numeric-string, type_minor: int|numeric-string, content: string|null, created_at: string, created_by: string, restored_rev: int|numeric-string|null}|false $row */
        $row = $this->compiler->within($select, $type, 'r.object_id')->fetchAssociative();

        return $row === false ? null : new ObjectRevision(
            $number,
            $row['content'] === null ? null : $this->content($type, new TypeVersion(new MajorVersion((int) $row['type_major']), new MinorVersion((int) $row['type_minor'])), $row['content']),
            RegistryRow::authorship($row['created_by'], $row['created_at']),
            self::number($row['restored_rev']),
        );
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
        $rows = $this->compiler->within($query, $type, 'r.object_id')->fetchAllAssociative();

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

    private function content(VisibleType $visible, TypeVersion $version, string $json): ObjectContent
    {
        $type = $visible->type;

        try {
            $then = $version->equals($type->version) ? $type->definition->fields : self::alsoShownNow($visible, $this->types->definitionIn($type, $version)->fields);

            return ObjectContentParser::shown($then, $json);
        } catch (ObjectNotValid $exception) {
            throw new \LogicException(\sprintf('A stored revision of the type "%s" is not valid.', $type->definition->name->value), previous: $exception);
        }
    }

    /** Only what has the same name and is shown as a whole: which other field is which is not known here. */
    private static function alsoShownNow(VisibleType $type, Fields $then): Fields
    {
        return $type->isWhole ? $then : new Fields(...array_filter(iterator_to_array($then), static fn(Field $field): bool => array_any(iterator_to_array($type->type->definition->fields), static fn(Field $now): bool => $now->name->value === $field->name->value && !$now instanceof MaskedField)));
    }
}
