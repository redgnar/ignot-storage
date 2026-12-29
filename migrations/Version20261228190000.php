<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Types and their versions';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $types = $schema->createTable('types');
        $types->addColumn('id', 'guid');
        $types->addColumn('name', 'string', ['length' => 24]);
        $types->addColumn('description', 'text');
        $types->addColumn('active_major', 'integer', ['notnull' => false]);
        $types->addColumn('active_minor', 'integer', ['notnull' => false]);
        // Locked by every write to the type: a sequence can commit its numbers out of order.
        $types->addColumn('last_change', 'bigint', ['default' => 0]);
        $types->addColumn('created_at', 'datetime_immutable');
        $types->setPrimaryKey(['id']);
        $types->addUniqueIndex(['name'], 'types_name_idx');

        $versions = $schema->createTable('type_versions');
        $versions->addColumn('type_id', 'guid');
        $versions->addColumn('major', 'integer');
        $versions->addColumn('minor', 'integer');
        $versions->addColumn('definition', 'text');
        $versions->addColumn('state', 'string', ['length' => 16]);
        $versions->addColumn('created_at', 'datetime_immutable');
        $versions->setPrimaryKey(['type_id', 'major', 'minor']);
        $versions->addForeignKeyConstraint('types', ['type_id'], ['id'], [], 'type_versions_type_fk');
    }
}
