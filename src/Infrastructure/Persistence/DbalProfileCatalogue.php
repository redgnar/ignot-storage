<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Access\Port\ProfileCatalogue;
use App\Application\Access\ProfileSummaries;
use App\Application\Access\ProfileSummary;
use App\Application\PageSize;
use App\Domain\Access\ProfileName;
use App\Domain\Objects\CallerIdentity;
use App\Domain\Objects\Signature;
use App\Domain\Types\Description;
use Doctrine\DBAL\Connection;

final readonly class DbalProfileCatalogue implements ProfileCatalogue
{
    public function __construct(private Connection $connection) {}

    public function list(PageSize $size, ?ProfileName $after): ProfileSummaries
    {
        $query = $this->connection->createQueryBuilder()
            ->select('name', 'description', 'changed_by', 'changed_at')
            ->from('profiles')
            ->orderBy('name')
            ->setMaxResults($size->value + 1);

        if ($after !== null) {
            $query->where('name > ' . $query->createNamedParameter($after->value));
        }

        /** @var list<array{name: string, description: string, changed_by: string|null, changed_at: string|null}> $rows */
        $rows = $query->fetchAllAssociative();

        return new ProfileSummaries(...array_map(
            static fn(array $row): ProfileSummary => new ProfileSummary(new ProfileName($row['name']), new Description($row['description']), $row['changed_at'] === null ? null : new Signature(
                $row['changed_by'] === null ? null : new CallerIdentity($row['changed_by']),
                new \DateTimeImmutable($row['changed_at'], new \DateTimeZone('UTC')),
            )),
            $rows,
        ));
    }
}
