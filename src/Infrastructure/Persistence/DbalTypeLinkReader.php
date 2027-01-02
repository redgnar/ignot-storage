<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Objects\Port\TypeLinkReader;
use App\Application\Objects\TypeLink;
use App\Application\Objects\TypeLinks;
use App\Domain\Types\TypeName;
use Doctrine\DBAL\Connection;

final readonly class DbalTypeLinkReader implements TypeLinkReader
{
    public function __construct(private Connection $connection) {}

    public function links(): TypeLinks
    {
        /** @var list<array{string, string}> $rows */
        $rows = $this->connection->fetchAllNumeric('SELECT DISTINCT s.name, t.name FROM type_references r JOIN types s ON s.id = r.type_id JOIN types t ON t.id = r.target_id');

        return new TypeLinks(...array_map(static fn(array $row): TypeLink => new TypeLink(new TypeName($row[0]), new TypeName($row[1])), $rows));
    }
}
