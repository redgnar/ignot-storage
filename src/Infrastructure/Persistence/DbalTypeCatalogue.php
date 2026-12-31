<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\PageSize;
use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\SearchWords;
use App\Application\Types\TypeNames;
use App\Application\Types\TypeSummaries;
use App\Application\Types\TypeSummary;
use App\Domain\Types\Description;
use App\Domain\Types\MajorVersion;
use App\Domain\Types\MinorVersion;
use App\Domain\Types\TypeName;
use App\Domain\Types\TypeVersion;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class DbalTypeCatalogue implements TypeCatalogue
{
    public function __construct(private Connection $connection) {}

    public function search(SearchWords $words, PageSize $size, ?TypeName $after, ?TypeNames $among = null): TypeSummaries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('name', 'description', 'active_major', 'active_minor')
            ->from('types')
            ->where('active_major IS NOT NULL')
            ->orderBy('name')
            ->setMaxResults($size->value + 1);

        if ($after !== null) {
            $query->andWhere('name > ' . $query->createNamedParameter($after->value));
        }

        if ($among !== null) {
            $names = array_map(static fn(TypeName $name): string => $name->value, iterator_to_array($among, false));
            $query->andWhere('name IN (' . $query->createNamedParameter($names, ArrayParameterType::STRING) . ')');
        }

        foreach ($words as $word) {
            $query->andWhere(\sprintf("search_text LIKE %s ESCAPE '!'", $query->createNamedParameter(SearchText::pattern($word))));
        }

        /** @var list<array{name: string, description: string, active_major: int|numeric-string, active_minor: int|numeric-string}> $rows */
        $rows = $query->fetchAllAssociative();

        return new TypeSummaries(...array_map(
            static fn(array $row): TypeSummary => new TypeSummary(
                new TypeName($row['name']),
                new Description($row['description']),
                new TypeVersion(new MajorVersion((int) $row['active_major']), new MinorVersion((int) $row['active_minor'])),
            ),
            $rows,
        ));
    }
}
