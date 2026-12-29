<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Types\Port\TypeCatalogue;
use App\Application\Types\TypeSummary;
use App\Domain\Types\Version;
use Doctrine\DBAL\Connection;

final readonly class DbalTypeCatalogue implements TypeCatalogue
{
    public function __construct(private Connection $connection) {}

    public function search(array $words, int $limit, ?string $after): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('name', 'description', 'active_major', 'active_minor')
            ->from('types')
            ->where('active_major IS NOT NULL')
            ->orderBy('name')
            ->setMaxResults($limit);

        if ($after !== null) {
            $query->andWhere('name > ' . $query->createNamedParameter($after));
        }

        foreach ($words as $word) {
            $query->andWhere(\sprintf("search_text LIKE %s ESCAPE '!'", $query->createNamedParameter(SearchText::pattern($word))));
        }

        /** @var list<array{name: string, description: string, active_major: int|numeric-string, active_minor: int|numeric-string}> $rows */
        $rows = $query->fetchAllAssociative();

        return array_map(
            static fn(array $row): TypeSummary => new TypeSummary($row['name'], $row['description'], new Version((int) $row['active_major'], (int) $row['active_minor'])),
            $rows,
        );
    }
}
