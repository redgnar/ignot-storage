<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Why a migration goes no further';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $jobs = $schema->getTable('migration_jobs');
        $jobs->addColumn('is_begun', 'boolean', ['default' => false]);
        $jobs->addColumn('trouble', 'text', ['notnull' => false]);
    }
}
