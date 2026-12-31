<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The migrations of types that have objects';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $types = $schema->getTable('types');
        $types->addColumn('migration_id', 'guid', ['notnull' => false]);
        $types->addColumn('had_files', 'boolean', ['default' => false]);

        $jobs = $schema->createTable('migration_jobs');
        $jobs->addColumn('id', 'guid');
        $jobs->addColumn('type_id', 'guid');
        $jobs->addColumn('from_major', 'integer');
        $jobs->addColumn('from_minor', 'integer');
        $jobs->addColumn('request', 'text');
        $jobs->addColumn('state', 'string', ['length' => 16]);
        $jobs->addColumn('total', 'bigint', ['notnull' => false]);
        $jobs->addColumn('copied', 'bigint');
        $jobs->addColumn('failed', 'bigint');
        $jobs->addColumn('emptied', 'text');
        $jobs->addColumn('place', 'guid', ['notnull' => false]);
        $jobs->addColumn('watched', 'text');
        $jobs->addColumn('obstacle', 'text', ['notnull' => false]);
        $jobs->addColumn('has_tables', 'boolean');
        $jobs->addColumn('created_at', 'datetime_immutable');
        $jobs->addColumn('ended_at', 'datetime_immutable', ['notnull' => false]);
        $jobs->setPrimaryKey(['id']);
        $jobs->addIndex(['type_id', 'id'], 'migration_jobs_type_idx');
        $jobs->addForeignKeyConstraint('types', ['type_id'], ['id'], [], 'migration_jobs_type_fk');
    }
}
