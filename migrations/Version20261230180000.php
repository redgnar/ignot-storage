<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Which fields point at which types';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $references = $schema->createTable('type_references');
        $references->addColumn('type_id', 'guid');
        $references->addColumn('field', 'string', ['length' => 64]);
        $references->addColumn('target_id', 'guid');
        $references->setPrimaryKey(['type_id', 'field']);
        $references->addIndex(['target_id'], 'type_references_target_idx');
        $references->addForeignKeyConstraint('types', ['type_id'], ['id'], [], 'type_references_type_fk');
        $references->addForeignKeyConstraint('types', ['target_id'], ['id'], [], 'type_references_target_fk');
    }
}
