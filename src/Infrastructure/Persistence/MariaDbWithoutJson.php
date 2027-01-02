<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Platforms\MariaDBPlatform;

/** For reading many tables. Doctrine looks through the checks of all of them for every long text, to see whether it is a JSON column. */
final class MariaDbWithoutJson extends MariaDBPlatform
{
    public function getColumnTypeSQLSnippet(string $tableAlias, string $databaseName): string
    {
        return $tableAlias . '.DATA_TYPE';
    }
}
