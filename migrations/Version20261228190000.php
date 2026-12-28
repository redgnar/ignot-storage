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
        return 'Types, their versions, the registry of objects and the change log';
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

        $objects = $schema->createTable('objects');
        $objects->addColumn('id', 'guid');
        $objects->addColumn('type_id', 'guid');
        $objects->addColumn('rev', 'integer');
        $objects->addColumn('created_at', 'datetime_immutable');
        $objects->setPrimaryKey(['id']);
        $objects->addIndex(['type_id', 'id'], 'objects_type_idx');
        $objects->addForeignKeyConstraint('types', ['type_id'], ['id'], [], 'objects_type_fk');

        $changes = $schema->createTable('change_log');
        $changes->addColumn('seq', 'bigint');
        $changes->addColumn('object_id', 'guid');
        $changes->addColumn('operation', 'string', ['length' => 16]);
        $changes->addColumn('created_at', 'datetime_immutable');
        $changes->setPrimaryKey(['seq']);
        $changes->addIndex(['object_id', 'seq'], 'change_log_object_idx');
        $changes->addForeignKeyConstraint('objects', ['object_id'], ['id'], [], 'change_log_object_fk');

        // One row, locked by every write: a sequence can commit its numbers out of order.
        $counter = $schema->createTable('change_counter');
        $counter->addColumn('id', 'integer');
        $counter->addColumn('last_seq', 'bigint');
        $counter->setPrimaryKey(['id']);
    }
}
