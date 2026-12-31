<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'An object that is written after a migration of its type has no owner of the former version';
    }

    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        foreach ($schema->getTables() as $table) {
            $name = $table->getObjectName()->getUnqualifiedName()->getValue();

            if (preg_match('/^data_.+_objects$/D', $name) !== 1 || !$table->hasColumn('owner_id') || !$table->getColumn('owner_id')->getNotnull()) {
                continue;
            }

            if (!$this->platform instanceof SQLitePlatform) {
                $table->getColumn('owner_id')->setNotnull(false);

                continue;
            }

            // The schema API would drop the table, which others point at.
            foreach ([
                'DROP INDEX ix1_' . $name,
                \sprintf('ALTER TABLE %s ADD COLUMN owner_new CHAR(36) DEFAULT NULL', $name),
                \sprintf('UPDATE %s SET owner_new = owner_id', $name),
                \sprintf('ALTER TABLE %s DROP COLUMN owner_id', $name),
                \sprintf('ALTER TABLE %s RENAME COLUMN owner_new TO owner_id', $name),
                \sprintf('CREATE INDEX ix1_%1$s ON %1$s (owner_id, id)', $name),
            ] as $statement) {
                $this->addSql($statement);
            }
        }
    }
}
