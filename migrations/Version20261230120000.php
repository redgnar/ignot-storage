<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SQLite writes while somebody reads';
    }

    /** SQLite changes its journal outside a transaction only. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($this->platform instanceof SQLitePlatform) {
            $this->addSql('PRAGMA journal_mode = WAL');
        }
    }
}
