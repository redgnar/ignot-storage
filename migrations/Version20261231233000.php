<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Which fields the rules of an access profile were written for';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('profiles')->addColumn('checked', 'text', ['notnull' => false]);
        $schema->getTable('type_versions')->addColumn('beginnings', 'text', ['notnull' => false]);
    }
}
