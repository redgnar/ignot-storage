<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Types are searched by text and listed by name';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $types = $schema->getTable('types');
        $types->addColumn('search_text', 'text', ['default' => '']);

        // The order of names is the order of bytes, as on the other databases.
        if ($this->platform instanceof PostgreSQLPlatform) {
            $types->getColumn('name')->setPlatformOption('collation', 'C');
        }
    }
}
