<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Who changed a type or a profile last';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        foreach (['types', 'profiles'] as $table) {
            $schema->getTable($table)->addColumn('changed_by', 'string', ['length' => 200, 'notnull' => false]);
            $schema->getTable($table)->addColumn('changed_at', 'datetime_immutable', ['notnull' => false]);
        }
    }
}
