<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\Access\ProfileSummaries;
use App\Application\Access\ProfileSummary;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use App\Domain\Types\Description;
use Doctrine\DBAL\Connection;

final readonly class DbalProfileCatalogue implements ProfileCatalogue
{
    public function __construct(private Connection $connection) {}

    public function list(PageSize $size, ?ProfileName $after): ProfileSummaries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('name', 'description')
            ->from('profiles')
            ->orderBy('name')
            ->setMaxResults($size->value + 1);

        if ($after !== null) {
            $query->where('name > ' . $query->createNamedParameter($after->value));
        }

        /** @var list<array{name: string, description: string}> $rows */
        $rows = $query->fetchAllAssociative();

        return new ProfileSummaries(...array_map(
            static fn(array $row): ProfileSummary => new ProfileSummary(new ProfileName($row['name']), new Description($row['description'])),
            $rows,
        ));
    }
}
