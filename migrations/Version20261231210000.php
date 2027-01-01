<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What became of the fields of a former version, and which changes it made';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $versions = $schema->getTable('type_versions');
        $versions->addColumn('changes_before', 'bigint', ['default' => 0]);
        $versions->addColumn('became', 'text', ['notnull' => false]);
    }
}
