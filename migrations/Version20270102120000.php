<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'What tells a store that was brought back from a copy from what it was before';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('store_mark');
        $table->addColumn('id', 'smallint');
        $table->addColumn('mark', 'string', ['length' => 8]);
        $table->setPrimaryKey(['id']);
    }
}
